<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Exception\MigrationNotFoundException;
use KaririCode\ORM\Exception\MigrationRevertFailedException;
use KaririCode\ORM\Exception\MigrationVersionTakenException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── MigrationExecutorTest ────────────────────────────────────────────

/**
 * Runs against a real in-memory SQLite database: SQLite DDL is transactional,
 * so a migration that fails halfway must leave no table and no version row.
 */
final class MigrationExecutorTest extends TestCase
{
    private Connection          $connection;
    private MigrationRepository $repository;
    private MigrationExecutor   $executor;

    protected function setUp(): void
    {
        $this->connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
        // No dialect passed: the default must follow the driver (sqlite)
        $this->repository = new MigrationRepository($this->connection);
        $this->executor   = new MigrationExecutor($this->connection, $this->repository);
    }

    #[Test]
    public function migrateAppliesPendingMigrationsInVersionOrder(): void
    {
        $executed = $this->executor->migrate([
            $this->tableMigration('20260102000000', 'b_table'),
            $this->tableMigration('20260101000000', 'a_table'),
        ]);

        self::assertSame(['20260101000000', '20260102000000'], $executed);
        self::assertSame(['20260101000000', '20260102000000'], $this->repository->appliedVersions());
        self::assertTrue($this->tableExists('a_table'));
        self::assertTrue($this->tableExists('b_table'));
        self::assertFalse($this->connection->inTransaction(), 'each migration commits');
    }

    #[Test]
    public function migrateSkipsAlreadyAppliedMigrations(): void
    {
        $first = $this->tableMigration('20260101000000', 'a_table');
        $this->executor->migrate([$first]);

        $executed = $this->executor->migrate([$first, $this->tableMigration('20260102000000', 'b_table')]);

        self::assertSame(['20260102000000'], $executed);
    }

    #[Test]
    public function migrateReturnsEmptyWhenAllApplied(): void
    {
        $migration = $this->tableMigration('20260101000000', 'a_table');
        $this->executor->migrate([$migration]);

        self::assertSame([], $this->executor->migrate([$migration]));
    }

    #[Test]
    public function rollbackRevertsLastAppliedMigration(): void
    {
        $first  = $this->tableMigration('20260101000000', 'a_table');
        $second = $this->tableMigration('20260102000000', 'b_table');
        $this->executor->migrate([$first, $second]);

        self::assertSame('20260102000000', $this->executor->rollback([$first, $second]));
        self::assertSame(['20260101000000'], $this->repository->appliedVersions());
        self::assertFalse($this->tableExists('b_table'));
        self::assertTrue($this->tableExists('a_table'));
        self::assertFalse($this->connection->inTransaction(), 'the reversal commits');
    }

    /** The branch of 20260101 is merged after 20260102 was deployed. */
    #[Test]
    public function aMigrationThatArrivesLateIsTheFirstToBeReverted(): void
    {
        $early = $this->tableMigration('20260102000000', 'b_table');
        $late  = $this->tableMigration('20260101000000', 'a_table');
        $this->executor->migrate([$early]);

        self::assertSame(['20260101000000'], $this->executor->migrate([$late, $early]));
        self::assertSame('20260101000000', $this->executor->rollback([$late, $early]));
        self::assertFalse($this->tableExists('a_table'));
        self::assertTrue($this->tableExists('b_table'), 'what was deployed before stays');
        self::assertSame(['20260102000000'], $this->repository->appliedVersions());
    }

    /** @return iterable<string, array{\Closure(MigrationExecutor, Migration...): mixed}> */
    public static function operations(): iterable
    {
        yield 'migrate' => [static fn(MigrationExecutor $executor, Migration ...$migrations): array => $executor->migrate(array_values($migrations))];
        yield 'rollback' => [static fn(MigrationExecutor $executor, Migration ...$migrations): ?string => $executor->rollback(array_values($migrations))];
        yield 'dry run' => [static fn(MigrationExecutor $executor, Migration ...$migrations): array => $executor->dryRun(array_values($migrations))];
        yield 'pending' => [static fn(MigrationExecutor $executor, Migration ...$migrations): array => $executor->pending(array_values($migrations))];
    }

    /** @param \Closure(MigrationExecutor, Migration...): mixed $operation */
    #[DataProvider('operations')]
    #[Group('fail-closed')]
    #[Test]
    public function twoMigrationsOfOneVersionAreRefusedBeforeAnythingRuns(\Closure $operation): void
    {
        $this->assertVersionRefused($operation);

        self::assertSame([], $this->connection->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'not even the history is created');
    }

    /** @param \Closure(MigrationExecutor, Migration...): mixed $operation */
    #[DataProvider('operations')]
    #[Group('fail-closed')]
    #[Test]
    public function theyAreRefusedAfterOneOfThemWasApplied(\Closure $operation): void
    {
        $this->executor->migrate([$this->tableMigration('20260103000000', 'c_table')]);

        $this->assertVersionRefused($operation);

        self::assertSame(['20260103000000'], $this->repository->appliedVersions());
        self::assertTrue($this->tableExists('c_table'));
        self::assertFalse($this->tableExists('a_table'));
    }

    #[Test]
    public function rollbackReturnsNullWhenNothingApplied(): void
    {
        self::assertNull($this->executor->rollback([]));
    }

    #[Test]
    public function failedMigrationRollsBackItsChangesAndIsNotRecorded(): void
    {
        $failing = new class implements Migration {
            public function version(): string
            {
                return '20260103000000';
            }
            public function description(): string
            {
                return 'fails halfway';
            }
            public function up(DatabaseConnection $connection): void
            {
                $connection->execute('CREATE TABLE half_done (id INTEGER PRIMARY KEY)');
                throw new \RuntimeException('boom');
            }
            public function down(DatabaseConnection $connection): void {}
        };

        try {
            $this->executor->migrate([$failing]);
            self::fail('MigrationException expected');
        } catch (MigrationException $e) {
            self::assertStringNotContainsString('boom', $e->getMessage(), 'the database error stays out of the message (E-047)');
            self::assertSame('boom', $e->getPrevious()?->getMessage());
        }

        self::assertSame([], $this->repository->appliedVersions());
        self::assertFalse($this->tableExists('half_done'));
        self::assertFalse($this->connection->inTransaction());
    }

    #[Test]
    public function pendingReturnsUnappliedMigrations(): void
    {
        $first  = $this->tableMigration('20260101000000', 'a_table');
        $second = $this->tableMigration('20260102000000', 'b_table');
        $this->executor->migrate([$first]);

        $pending = $this->executor->pending([$first, $second]);

        self::assertCount(1, $pending);
        self::assertSame('20260102000000', $pending[0]->version());
    }

    #[Test]
    public function pendingOnAFreshDatabaseListsEveryMigration(): void
    {
        $pending = $this->executor->pending([$this->tableMigration('20260101000000', 'a_table')]);

        self::assertSame(['20260101000000'], array_map(static fn(Migration $m): string => $m->version(), $pending));
    }

    #[Test]
    public function aDryRunNamesThePendingOnesInVersionOrder(): void
    {
        $first  = $this->tableMigration('20260101000000', 'a_table');
        $second = $this->tableMigration('20260102000000', 'b_table');
        $third  = $this->tableMigration('20260103000000', 'c_table');
        $dryRun = fn(): array => array_map(static fn(Migration $m): string => $m->version(), $this->executor->dryRun([$third, $first, $second]));

        self::assertSame(['20260101000000', '20260102000000', '20260103000000'], $dryRun());
        self::assertFalse($this->tableExists('_orm_migrations'));

        $this->executor->migrate([$first]);
        self::assertSame(['20260102000000', '20260103000000'], $dryRun());
        self::assertFalse($this->tableExists('b_table'));
    }

    #[Test]
    public function aVersionWithoutItsMigrationIsNotReverted(): void
    {
        $this->executor->migrate([$this->tableMigration('20260101000000', 'a_table')]);

        try {
            $this->executor->rollback([$this->tableMigration('20260102000000', 'b_table')]);
            self::fail('A migration that is not there was reverted.');
        } catch (MigrationNotFoundException $refused) {
            self::assertSame('20260101000000', $refused->version);
        }
        self::assertSame(['20260101000000'], $this->repository->appliedVersions());
    }

    #[Test]
    public function aRevertThatFailsChangesNothing(): void
    {
        $migration = $this->tableMigration('20260101000000', 'a_table');
        $this->executor->migrate([$migration]);
        $this->connection->execute('DROP TABLE a_table');

        try {
            $this->executor->rollback([$migration]);
            self::fail('The failure of down() was swallowed.');
        } catch (MigrationRevertFailedException $failure) {
            self::assertSame('20260101000000', $failure->version);
            self::assertInstanceOf(QueryException::class, $failure->getPrevious());
        }
        self::assertSame(['20260101000000'], $this->repository->appliedVersions());
        self::assertFalse($this->connection->inTransaction());
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Gives $operation two migrations of version 20260103000000, in both orders, after one of another version.
     *
     * @param \Closure(MigrationExecutor, Migration...): mixed $operation
     */
    private function assertVersionRefused(\Closure $operation): void
    {
        /** @var \ArrayObject<int, string> $ran */
        $ran   = new \ArrayObject();
        $other = $this->tableMigration('20260101000000', 'a_table');
        $noted = new MigrationFixture('20260103000000', $ran);
        $table = $this->tableMigration('20260103000000', 'c_table');

        foreach ([[$noted, $table], [$table, $noted]] as [$first, $second]) {
            try {
                $operation($this->executor, $other, $first, $second);
                self::fail('Two migrations of one version were taken.');
            } catch (MigrationVersionTakenException $refused) {
                self::assertSame(5297, $refused->getCode());
                self::assertSame('20260103000000', $refused->version);
                self::assertStringContainsString(get_debug_type($first) . ' and by ' . get_debug_type($second), $refused->getMessage());
            }
        }
        self::assertSame([], $ran->getArrayCopy(), 'neither up() nor down() runs');
    }

    private function tableMigration(string $version, string $table): Migration
    {
        return new readonly class ($version, $table) implements Migration {
            public function __construct(private string $v, private string $t) {}
            public function version(): string
            {
                return $this->v;
            }
            public function description(): string
            {
                return "create {$this->t}";
            }
            public function up(DatabaseConnection $connection): void
            {
                $connection->execute("CREATE TABLE {$this->t} (id INTEGER PRIMARY KEY)");
            }
            public function down(DatabaseConnection $connection): void
            {
                $connection->execute("DROP TABLE {$this->t}");
            }
        };
    }

    private function tableExists(string $table): bool
    {
        return $this->connection->fetchOne(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = :n",
            ['n' => $table],
        ) !== null;
    }
}

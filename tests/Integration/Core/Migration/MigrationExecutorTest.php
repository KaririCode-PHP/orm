<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Exception\MigrationNotFoundException;
use KaririCode\ORM\Exception\MigrationRevertFailedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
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

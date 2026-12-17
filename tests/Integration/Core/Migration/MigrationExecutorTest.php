<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Exception\MigrationException;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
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

    public function testMigrateAppliesPendingMigrationsInVersionOrder(): void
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

    public function testMigrateSkipsAlreadyAppliedMigrations(): void
    {
        $first = $this->tableMigration('20260101000000', 'a_table');
        $this->executor->migrate([$first]);

        $executed = $this->executor->migrate([$first, $this->tableMigration('20260102000000', 'b_table')]);

        self::assertSame(['20260102000000'], $executed);
    }

    public function testMigrateReturnsEmptyWhenAllApplied(): void
    {
        $migration = $this->tableMigration('20260101000000', 'a_table');
        $this->executor->migrate([$migration]);

        self::assertSame([], $this->executor->migrate([$migration]));
    }

    public function testRollbackRevertsLastAppliedMigration(): void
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

    public function testRollbackReturnsNullWhenNothingApplied(): void
    {
        self::assertNull($this->executor->rollback([]));
    }

    public function testFailedMigrationRollsBackItsChangesAndIsNotRecorded(): void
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
            self::assertStringContainsString('boom', $e->getMessage());
        }

        self::assertSame([], $this->repository->appliedVersions());
        self::assertFalse($this->tableExists('half_done'));
        self::assertFalse($this->connection->inTransaction());
    }

    public function testPendingReturnsUnappliedMigrations(): void
    {
        $first  = $this->tableMigration('20260101000000', 'a_table');
        $second = $this->tableMigration('20260102000000', 'b_table');
        $this->executor->migrate([$first]);

        $pending = $this->executor->pending([$first, $second]);

        self::assertCount(1, $pending);
        self::assertSame('20260102000000', $pending[0]->version());
    }

    public function testPendingOnAFreshDatabaseListsEveryMigration(): void
    {
        $pending = $this->executor->pending([$this->tableMigration('20260101000000', 'a_table')]);

        self::assertSame(['20260101000000'], array_map(static fn(Migration $m): string => $m->version(), $pending));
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

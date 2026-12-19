<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use KaririCode\ORM\Contract\DatabaseConnection;
use PHPUnit\Framework\Attributes\Test;

/** The migration lock as a MySQL/MariaDB GET_LOCK() (ORM_TEST_MYSQL_*). */
final class MySqlMigrationLockTest extends MigrationLockTestCase
{
    #[Test]
    public function aMigrationCannotCommitTheCallersTransaction(): void
    {
        $db = $this->connection();
        $db->beginTransaction();
        try {
            $this->expectException(\KaririCode\ORM\Exception\MigrationInTransactionException::class);
            (new MigrationExecutor($db, new MigrationRepository($db)))->migrate([]);
        } finally {
            $db->rollBack();
        }
    }

    #[Test]
    public function ddlCanBeAppliedAndReversedDespiteImplicitCommits(): void
    {
        $db = $this->connection();
        $repo = new MigrationRepository($db);
        $executor = new MigrationExecutor($db, $repo);
        $migration = new class implements Migration {
            public function version(): string
            {
                return '29990101_000000_000000';
            }

            public function description(): string
            {
                return 'Create migration probe';
            }

            public function up(DatabaseConnection $connection): void
            {
                $connection->execute('CREATE TABLE migration_ddl_probe (id INTEGER PRIMARY KEY)');
            }

            public function down(DatabaseConnection $connection): void
            {
                $connection->execute('DROP TABLE migration_ddl_probe');
            }
        };
        try {
            self::assertSame([$migration->version()], $executor->migrate([$migration]));
            self::assertTrue($repo->isApplied($migration));
            self::assertSame($migration->version(), $executor->rollback([$migration]));
            self::assertFalse($repo->isApplied($migration));
            self::assertFalse($db->inTransaction());
        } finally {
            $db->execute('DROP TABLE IF EXISTS migration_ddl_probe');
            $repo->markReverted($migration);
        }
    }

    protected function connection(): Connection
    {
        return Databases::mysql($this);
    }

    protected function hold(Connection $other): void
    {
        $other->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => MigrationExecutor::LOCK_NAME]);
    }

    protected function release(Connection $other): void
    {
        $other->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => MigrationExecutor::LOCK_NAME]);
    }

    protected function tryHold(Connection $other): bool
    {
        $row = $other->fetchOne('SELECT GET_LOCK(:name, 0) AS held', ['name' => MigrationExecutor::LOCK_NAME]);

        return filter_var($row['held'] ?? null, FILTER_VALIDATE_INT) === 1;
    }
}

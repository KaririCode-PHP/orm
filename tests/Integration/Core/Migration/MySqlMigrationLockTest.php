<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Tests\Support\Databases;

/** The migration lock as a MySQL/MariaDB GET_LOCK() (ORM_TEST_MYSQL_*). */
final class MySqlMigrationLockTest extends MigrationLockTestCase
{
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

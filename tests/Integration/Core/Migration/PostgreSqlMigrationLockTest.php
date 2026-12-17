<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Tests\Support\Databases;

/** The migration lock as a PostgreSQL session advisory lock (ORM_TEST_PGSQL_*). */
final class PostgreSqlMigrationLockTest extends MigrationLockTestCase
{
    protected function connection(): Connection
    {
        return Databases::pgsql($this);
    }

    protected function hold(Connection $other): void
    {
        $other->fetchOne('SELECT pg_advisory_lock(:key)', ['key' => MigrationExecutor::LOCK_KEY]);
    }

    protected function release(Connection $other): void
    {
        $other->fetchOne('SELECT pg_advisory_unlock(:key)', ['key' => MigrationExecutor::LOCK_KEY]);
    }

    protected function tryHold(Connection $other): bool
    {
        return ($other->fetchOne('SELECT pg_try_advisory_lock(:key) AS held', ['key' => MigrationExecutor::LOCK_KEY])['held'] ?? false) === true;
    }
}

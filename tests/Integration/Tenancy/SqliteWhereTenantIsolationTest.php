<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Tenancy;

use KaririCode\ORM\Connection\Connection;
use KaririCode\ORM\Connection\ConnectionConfig;
use KaririCode\ORM\Connection\Strategy\MySqlTenantStrategy;

/** The MySQL strategy's WHERE-based isolation, on SQLite in memory. */
final class SqliteWhereTenantIsolationTest extends WhereTenantIsolationTestCase
{
    protected function connection(): Connection
    {
        return new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: new MySqlTenantStrategy());
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Connection\Strategy\MySqlTenantStrategy;
use PHPUnit\Framework\Attributes\Group;

/** The MySQL strategy's WHERE-based isolation, on SQLite in memory. */
#[Group('fail-closed')]
final class SqliteWhereTenantIsolationTest extends WhereTenantIsolationTestCase
{
    protected function connection(): Connection
    {
        return new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: new MySqlTenantStrategy());
    }
}

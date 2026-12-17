<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** WHERE-based isolation on MySQL/MariaDB (ORM_TEST_MYSQL_*; skipped without a server). */
final class MySqlWhereTenantIsolationTest extends WhereTenantIsolationTestCase
{
    protected function connection(): Connection
    {
        return Databases::mysql($this);
    }
}

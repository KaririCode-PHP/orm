<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

final class PostgreSqlAuditTrailTest extends AuditTrailTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }
}

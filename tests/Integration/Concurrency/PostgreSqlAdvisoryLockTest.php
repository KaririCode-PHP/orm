<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Concurrency;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

final class PostgreSqlAdvisoryLockTest extends AdvisoryLockTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }
}

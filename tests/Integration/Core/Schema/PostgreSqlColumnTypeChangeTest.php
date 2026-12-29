<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

final class PostgreSqlColumnTypeChangeTest extends ColumnTypeChangeTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }
}

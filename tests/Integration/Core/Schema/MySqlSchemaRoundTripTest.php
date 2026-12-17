<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** The schema round trip on MySQL/MariaDB: the current database as 'public', AUTO_INCREMENT (ORM_TEST_MYSQL_*). */
final class MySqlSchemaRoundTripTest extends SchemaRoundTripTestCase
{
    protected function connect(): Connection
    {
        return Databases::mysql($this);
    }
}

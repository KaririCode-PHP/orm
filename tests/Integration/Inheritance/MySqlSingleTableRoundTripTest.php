<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** The single-table round trip on MySQL/MariaDB: information_schema of the current database, AUTO_INCREMENT (ORM_TEST_MYSQL_*). */
final class MySqlSingleTableRoundTripTest extends SingleTableRoundTripTestCase
{
    protected function connect(): Connection
    {
        return Databases::mysql($this);
    }
}

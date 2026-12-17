<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** The single-table round trip on SQLite: the pragma catalog, INTEGER PRIMARY KEY AUTOINCREMENT. */
final class SqliteSingleTableRoundTripTest extends SingleTableRoundTripTestCase
{
    protected function connect(): Connection
    {
        return Databases::sqlite();
    }
}

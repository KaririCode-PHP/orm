<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** The schema round trip on SQLite: pragma_table_info, pragma_index_list, INTEGER PRIMARY KEY. */
final class SqliteSchemaRoundTripTest extends SchemaRoundTripTestCase
{
    protected function connect(): Connection
    {
        return Databases::sqlite();
    }
}

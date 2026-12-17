<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** The schema round trip on PostgreSQL: information_schema, pg_indexes, identity columns (ORM_TEST_PGSQL_*). */
final class PostgreSqlSchemaRoundTripTest extends SchemaRoundTripTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }
}

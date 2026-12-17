<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** The single-table round trip on PostgreSQL: information_schema, identity column, the subclass index (ORM_TEST_PGSQL_*). */
final class PostgreSqlSingleTableRoundTripTest extends SingleTableRoundTripTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }
}

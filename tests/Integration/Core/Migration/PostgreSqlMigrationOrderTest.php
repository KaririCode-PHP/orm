<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;

/** By applied_at, a timestamptz with microseconds (ORM_TEST_PGSQL_*). */
#[CoversClass(MigrationExecutor::class)]
#[CoversClass(MigrationRepository::class)]
final class PostgreSqlMigrationOrderTest extends MigrationOrderTestCase
{
    #[\Override]
    protected function connection(): Connection
    {
        return Databases::pgsql($this);
    }
}

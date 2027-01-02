<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;

/** By applied_at, a DATETIME(6), on MySQL and MariaDB (ORM_TEST_MYSQL_*). */
#[CoversClass(MigrationExecutor::class)]
#[CoversClass(MigrationRepository::class)]
final class MySqlMigrationOrderTest extends MigrationOrderTestCase
{
    #[\Override]
    protected function connection(): Connection
    {
        return Databases::mysql($this);
    }
}

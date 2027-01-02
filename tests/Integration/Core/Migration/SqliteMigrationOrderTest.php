<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Migration;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;

/** By rowid: applied_at has whole seconds on SQLite, and all of these are applied within one. */
#[CoversClass(MigrationExecutor::class)]
#[CoversClass(MigrationRepository::class)]
final class SqliteMigrationOrderTest extends MigrationOrderTestCase
{
    #[\Override]
    protected function connection(): Connection
    {
        return Databases::sqlite();
    }
}

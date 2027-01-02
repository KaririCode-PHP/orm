<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;

/** INSERT … DEFAULT VALUES, on SQLite in memory. */
#[CoversClass(UnitOfWork::class)]
final class SqliteGeneratedIdAloneTest extends GeneratedIdAloneTestCase
{
    #[\Override]
    protected function connection(): Connection
    {
        return Databases::sqlite();
    }

    #[\Override]
    protected function generatedKey(): string
    {
        return 'INTEGER PRIMARY KEY';
    }
}

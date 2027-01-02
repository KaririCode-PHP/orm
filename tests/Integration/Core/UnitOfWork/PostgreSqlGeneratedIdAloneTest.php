<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;

/** INSERT … DEFAULT VALUES, on PostgreSQL (ORM_TEST_PGSQL_*). */
#[CoversClass(UnitOfWork::class)]
final class PostgreSqlGeneratedIdAloneTest extends GeneratedIdAloneTestCase
{
    #[\Override]
    protected function connection(): Connection
    {
        return Databases::pgsql($this);
    }

    #[\Override]
    protected function generatedKey(): string
    {
        return 'SERIAL PRIMARY KEY';
    }
}

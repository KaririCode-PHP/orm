<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\CoversClass;

/** INSERT … () VALUES (), on MySQL and MariaDB (ORM_TEST_MYSQL_*). */
#[CoversClass(UnitOfWork::class)]
final class MySqlGeneratedIdAloneTest extends GeneratedIdAloneTestCase
{
    #[\Override]
    protected function connection(): Connection
    {
        return Databases::mysql($this);
    }

    #[\Override]
    protected function generatedKey(): string
    {
        return 'INTEGER AUTO_INCREMENT PRIMARY KEY';
    }
}

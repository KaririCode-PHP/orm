<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\EndToEnd;

use KaririCode\ORM\Connection\Connection;
use KaririCode\ORM\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Tests\Support\Databases;

final class SqlitePersistenceLifecycleTest extends PersistenceLifecycleTestCase
{
    protected function connect(InMemoryQueryLogger $logger): Connection
    {
        return Databases::sqlite($logger);
    }

    protected function schema(): array
    {
        return [
            'DROP TABLE IF EXISTS articles',
            'CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)',
        ];
    }
}

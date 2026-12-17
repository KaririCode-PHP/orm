<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\EndToEnd;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Tests\Support\Databases;

final class MySqlPersistenceLifecycleTest extends PersistenceLifecycleTestCase
{
    protected function connect(InMemoryQueryLogger $logger): Connection
    {
        return Databases::mysql($this, $logger);
    }

    protected function schema(): array
    {
        return [
            'DROP TABLE IF EXISTS articles',
            'CREATE TABLE articles (id BIGINT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL, status VARCHAR(32) NOT NULL, version INT NOT NULL DEFAULT 0, created_at DATETIME(6) NULL, updated_at DATETIME(6) NULL, deleted_at DATETIME(6) NULL) ENGINE=InnoDB',
        ];
    }
}

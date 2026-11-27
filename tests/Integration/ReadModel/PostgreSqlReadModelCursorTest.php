<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\ReadModel;

use KaririCode\ORM\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

final class PostgreSqlReadModelCursorTest extends ReadModelCursorTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }

    protected function schema(): array
    {
        return ['DROP TABLE IF EXISTS rm_articles', 'CREATE TABLE rm_articles (id INTEGER PRIMARY KEY, title VARCHAR(50) NOT NULL)'];
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\ReadModel;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

final class SqliteReadModelCursorTest extends ReadModelCursorTestCase
{
    protected function connect(): Connection
    {
        return Databases::sqlite();
    }

    protected function schema(): array
    {
        return ['DROP TABLE IF EXISTS rm_articles', 'CREATE TABLE rm_articles (id INTEGER PRIMARY KEY, title TEXT NOT NULL)'];
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Sequence;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Tests\Support\Databases;

/** Sequence ids from NEXTVAL() on MariaDB (ORM_TEST_MYSQL_*; MySQL has no sequences). */
final class MySqlSequenceIdTest extends SequenceIdTestCase
{
    protected function connect(InMemoryQueryLogger $logger): Connection
    {
        return Databases::mysql($this, $logger);
    }

    protected function schema(): array
    {
        return [
            'DROP TABLE IF EXISTS invoices',
            'DROP TABLE IF EXISTS pooled_invoices',
            'DROP SEQUENCE IF EXISTS invoices_id_seq',
            'DROP SEQUENCE IF EXISTS pooled_invoices_seq',
            'CREATE SEQUENCE invoices_id_seq',
            'CREATE SEQUENCE pooled_invoices_seq INCREMENT BY 3',
            'CREATE TABLE invoices (id BIGINT PRIMARY KEY, number VARCHAR(32) NOT NULL) ENGINE=InnoDB',
            'CREATE TABLE pooled_invoices (id BIGINT PRIMARY KEY, number VARCHAR(32) NOT NULL) ENGINE=InnoDB',
        ];
    }
}

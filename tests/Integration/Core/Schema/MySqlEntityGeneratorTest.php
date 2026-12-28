<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Tests\Support\Databases;

/** Entity stubs of a MySQL/MariaDB database (ORM_TEST_MYSQL_*). */
final class MySqlEntityGeneratorTest extends EntityGeneratorTestCase
{
    protected function connect(): Connection
    {
        return Databases::mysql($this);
    }

    protected function tables(): array
    {
        return [
            'CREATE TABLE eg_stock_items (id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, address_2 VARCHAR(40), notes TEXT, price DECIMAL(10,2) NOT NULL, weight DOUBLE, opens TIME, placed_at DATETIME(6) NOT NULL, lock_version INT NOT NULL DEFAULT 0, deleted_at DATETIME(6) NULL)',
            'CREATE TABLE eg_order_lines (order_id INT NOT NULL, line_2 SMALLINT NOT NULL, sku VARCHAR(20), PRIMARY KEY (order_id, line_2))',
        ];
    }

    protected function types(): array
    {
        return ['id' => 'bigint', 'order_id' => 'bigint', 'address_2' => 'string', 'notes' => 'text', 'price' => 'decimal', 'weight' => 'float', 'opens' => 'string', 'placed_at' => 'datetime_immutable', 'deleted_at' => 'datetime_immutable', 'lock_version' => 'int'];
    }
}

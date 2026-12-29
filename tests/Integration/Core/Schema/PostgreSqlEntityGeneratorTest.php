<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Tests\Support\Databases;
use PHPUnit\Framework\Attributes\Test;

/** Entity stubs of a PostgreSQL database (ORM_TEST_PGSQL_*). */
final class PostgreSqlEntityGeneratorTest extends EntityGeneratorTestCase
{
    protected function connect(): Connection
    {
        return Databases::pgsql($this);
    }

    protected function tables(): array
    {
        return [
            'CREATE TABLE eg_stock_items (id SERIAL PRIMARY KEY, order_id BIGINT NOT NULL, address_2 VARCHAR(40), notes TEXT, price NUMERIC(10,2) NOT NULL, weight DOUBLE PRECISION, opens TIME, placed_at TIMESTAMPTZ NOT NULL, lock_version INTEGER NOT NULL DEFAULT 0, deleted_at TIMESTAMPTZ)',
            'CREATE TABLE eg_order_lines (order_id INTEGER NOT NULL, line_2 SMALLINT NOT NULL, sku VARCHAR(20), PRIMARY KEY (order_id, line_2))',
        ];
    }

    protected function types(): array
    {
        return ['id' => 'int', 'order_id' => 'bigint', 'address_2' => 'string', 'notes' => 'text', 'price' => 'decimal', 'weight' => 'float', 'opens' => 'string', 'placed_at' => 'datetime_immutable', 'deleted_at' => 'datetime_immutable', 'lock_version' => 'int'];
    }

    /** Without the flag a repository adds no tenant predicate, and the writes name no tenant. */
    #[Test]
    public function aTableWithRowSecurityGivesATenantScopedEntityOfItsSchema(): void
    {
        $this->connection->execute('DROP SCHEMA IF EXISTS eg_billing CASCADE');
        $this->connection->execute('CREATE SCHEMA eg_billing');
        $this->connection->execute('CREATE TABLE eg_billing.eg_invoices (id UUID PRIMARY KEY DEFAULT gen_random_uuid(), tenant_id VARCHAR(36) NOT NULL)');
        $this->connection->execute('ALTER TABLE eg_billing.eg_invoices ENABLE ROW LEVEL SECURITY');

        $invoices = (new AttributeReader())->read($this->generate('eg_invoices', 'eg_billing'));
        $items    = (new AttributeReader())->read($this->generate('eg_stock_items'));
        $this->connection->execute('DROP SCHEMA eg_billing CASCADE');

        self::assertSame([true, 'eg_billing', 'uuid', 'assigned'], [$invoices->rlsEnabled, $invoices->schema, $invoices->idColumn->type, $invoices->idColumn->idStrategy]);
        self::assertFalse($items->rlsEnabled);
    }
}

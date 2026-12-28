<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Entity ───────────────────────────────────────────────────────────

/**
 * Marks a class as an entity mapped to a table: the only mapping source
 * the ORM reads (no XML, YAML or mapping files).
 *
 * schema qualifies the table name unless it is 'public'. readOnly makes
 * persist(), save() of a known entity, remove() and forceDelete() throw
 * ReadOnlyException, and a change made in memory to a loaded instance is
 * never flushed.
 * rlsEnabled makes repository reads run inside a tenant transaction, which
 * throws TenancyException without an active tenant and sets the tenant on
 * the connection's strategy (PostgreSQL: set_config('app.current_tenant',
 * id, true)); MigrationGenerator enables RLS on a new table for it.
 *
 * Preconditions: the class implements Contract\Entity. With rlsEnabled the
 * class maps a string tenant_id column, and a PostgreSQL policy reads
 * app.current_tenant. Repositories add the tenant predicate on every
 * database; read models and direct connection calls do not.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'invoices', schema: 'billing', rlsEnabled: true)]
 * final class Invoice implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $meta = (new AttributeReader())->read(Invoice::class);
 *
 * assert($meta->qualifiedTable() === 'billing.invoices' && $meta->rlsEnabled && !$meta->readOnly);
 * ```
 *
 * References: ADR-001, ADR-007; SPEC-001 §3.1, §6.2.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Entity
{
    public function __construct(
        public readonly string $table,
        public readonly string $schema = 'public',
        public readonly bool $rlsEnabled = false,
        public readonly bool $readOnly = false,
    ) {}
}

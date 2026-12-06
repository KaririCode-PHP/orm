<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Index ────────────────────────────────────────────────────────────

/**
 * Declares an index on columns of the entity's table, at class level.
 *
 * Neither AttributeReader nor SchemaComparator reads it yet, so generated
 * migrations contain no index for it; runtime behaviour never depends on
 * it.
 *
 * Preconditions: columns are column names, not property names.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[Index(columns: ['tenant_id', 'created_at'], name: 'idx_orders_tenant')]`
 *
 * References: SPEC-001 §3.1, §10; QD-V433-COMPLIANCE (findings).
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final class Index
{
    /** @param list<string> $columns */
    public function __construct(
        public readonly array $columns,
        public readonly bool $unique = false,
        public readonly ?string $name = null,
        public readonly string $type = 'btree',
    ) {}
}

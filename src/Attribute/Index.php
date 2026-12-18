<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

use KaririCode\ORM\Exception\UnknownIndexColumnException;

// ── Index ────────────────────────────────────────────────────────────

/**
 * Declares an index on columns of the entity's table, at class level.
 *
 * AttributeReader resolves it into ClassMetadata::$indexes, named
 * {table}_{columns}_idx (_uniq when unique) unless a name is given;
 * SchemaComparator creates each one the live table lacks by name, in the
 * Dialect's DDL. type is the index method ('btree', 'hash', 'gin' …), used
 * where the database has it. Runtime behaviour never depends on it.
 *
 * Preconditions: columns are mapped column names, not property names
 * (UnknownIndexColumnException otherwise); embedded, soft-delete and version
 * columns count.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[Index(columns: ['tenant_id', 'created_at'], name: 'idx_orders_tenant')]`
 *
 * References: ADR-018; SPEC-001 §3.1, §10.1.
 *
 * @api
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

// ── IndexMetadata ────────────────────────────────────────────────────

/**
 * One #[Index] of an entity: its name, columns, uniqueness and method, as
 * SchemaComparator creates it.
 *
 * The name is the attribute's, or {table}_{columns}_idx (_uniq for a
 * unique index), shortened with a hash past 63 characters, PostgreSQL's
 * identifier limit, so the generated name is the one the database keeps.
 *
 * Preconditions: built by AttributeReader, which checks that every column
 * is mapped.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Mapping\IndexMetadata;
 *
 * $name = IndexMetadata::named(table: 'orders', columns: ['tenant_id', 'created_at'], unique: false);
 *
 * assert($name === 'orders_tenant_id_created_at_idx');
 * ```
 *
 * References: ADR-018; SPEC-001 §3.1, §10.1.
 *
 * @api
 */
final class IndexMetadata
{
    private const int MAX_NAME = 63;

    /** @param list<string> $columns */
    public function __construct(
        public readonly string $name,
        public readonly array  $columns,
        public readonly bool   $unique,
        public readonly string $type,
    ) {}

    /**
     * The default name of an index on $columns of $table.
     *
     * @param list<string> $columns
     */
    public static function named(string $table, array $columns, bool $unique): string
    {
        $name = $table . '_' . implode('_', $columns) . ($unique ? '_uniq' : '_idx');

        return strlen($name) <= self::MAX_NAME
            ? $name
            : substr(string: $name, offset: 0, length: self::MAX_NAME - 9) . '_' . substr(string: sha1($name), offset: 0, length: 8);
    }
}

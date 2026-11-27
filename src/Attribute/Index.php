<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Index ────────────────────────────────────────────────────────────

/**
 * Declares a database index on one or more columns.
 *
 * Applied at class level; the MigrationGenerator includes these in the
 * generated DDL. Runtime ORM behaviour is unaffected by Index declarations.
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

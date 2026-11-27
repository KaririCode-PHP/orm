<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Id ───────────────────────────────────────────────────────────────

/**
 * Marks a property as the entity's primary key.
 *
 * strategy options:
 *   'assigned'  — application provides the ID (default; recommended for UUIDs)
 *   'identity'  — DB-generated SERIAL / BIGSERIAL / IDENTITY column
 *   'sequence'  — explicit PostgreSQL sequence
 *
 * For UUIDs the recommended pattern is to generate the ID in the entity
 * constructor before persist, keeping strategy = 'assigned'.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Id
{
    public function __construct(
        public readonly string $strategy = 'assigned',
        public readonly ?string $sequenceName = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── EmbeddedMetadata ─────────────────────────────────────────────────

/**
 * Immutable descriptor for an #[Embedded] value-object property.
 *
 * The ReadonlyHydrator resolves the VO's properties and prefixes each
 * column name to produce the final column names in the parent table.
 */
final class EmbeddedMetadata
{
    /** @param class-string $class */
    public function __construct(
        public readonly string $propertyName,
        public readonly string $class,
        public readonly string $prefix,
        public readonly bool   $nullable,
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

// ── EmbeddedMetadata ─────────────────────────────────────────────────

/**
 * One #[Embedded] property: the object's class, the column prefix and
 * whether the object may be null.
 *
 * ReadonlyHydrator derives the columns, "{prefix}{property}" for each
 * stored property of the class, and reads and writes them;
 * ClassMetadata::$embeddedColumns lists them with their types for the
 * schema tooling.
 *
 * Preconditions: built by AttributeReader.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     new EmbeddedMetadata(
 *         propertyName: 'price', class: Money::class, prefix: 'price_', nullable: true,
 *     );
 *     // columns price_amount and price_currency
 *
 * References: SPEC-001 §3.1.
 *
 * @internal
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Embedded ─────────────────────────────────────────────────────────

/**
 * Maps a value object as embedded columns within the parent table.
 *
 * The ReadonlyHydrator flattens the VO's properties into the parent table
 * using the given prefix. Example: a Money VO with prefix='price_' maps
 * properties amount → price_amount and currency → price_currency.
 *
 * Embedded VOs must implement ValueObject and declare all properties
 * readonly (ARFA 1.3 §5.2).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Embedded
{
    /** @param class-string $class */
    public function __construct(
        public readonly string $class,
        public readonly string $prefix = '',
        public readonly bool $nullable = false,
    ) {}
}

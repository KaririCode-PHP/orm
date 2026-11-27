<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── DiscriminatorMetadata ────────────────────────────────────────────

/**
 * Immutable descriptor for Single Table Inheritance discriminator configuration.
 *
 * Carried by the parent entity's ClassMetadata. Child entities share the same
 * table; the discriminator column value selects the concrete PHP class during
 * hydration.
 */
final class DiscriminatorMetadata
{
    /** @param array<string, class-string> $map */
    public function __construct(
        public readonly string $column,
        public readonly array  $map,
    ) {}

    /** @return class-string|null */
    public function resolveClass(string $value): ?string
    {
        return $this->map[$value] ?? null;
    }

    public function resolveValue(string $class): ?string
    {
        return array_flip($this->map)[$class] ?? null;
    }
}

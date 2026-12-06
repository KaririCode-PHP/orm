<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── DiscriminatorMetadata ────────────────────────────────────────────

/**
 * The #[Discriminator] of an entity: the discriminator column and the map of
 * its values to classes, with lookups in both directions.
 *
 * ClassMetadata carries it, but hydration, the repositories and the unit
 * of work do not consult it yet (no Single Table Inheritance at runtime).
 *
 * Preconditions: map values are entity classes.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$meta->discriminator?->resolveClass('email')  // EmailEvent::class`
 *
 * References: SPEC-001 §3.1; QD-V433-COMPLIANCE (findings).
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Discriminator ────────────────────────────────────────────────────

/**
 * Single Table Inheritance metadata: the discriminator column and the map
 * of its values to concrete classes, declared on the parent entity.
 *
 * AttributeReader stores it in ClassMetadata::$discriminator. Hydration,
 * the repositories and the unit of work do not read it yet: rows are
 * hydrated as the class the repository was created for.
 *
 * Preconditions: map values are entity classes; child classes do not
 * repeat the attribute.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[Discriminator(column: 'kind', map: ['email' => EmailEvent::class])]`
 *
 * References: SPEC-001 §3.1; QD-V433-COMPLIANCE (findings).
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Discriminator
{
    /** @param array<string, class-string> $map */
    public function __construct(
        public readonly string $column,
        public readonly array $map,
    ) {}
}

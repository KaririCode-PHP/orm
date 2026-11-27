<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

// ── Timestampable ────────────────────────────────────────────────────

/**
 * Marks an entity for automatic created_at / updated_at population.
 *
 * TimestampableBehavior reads this attribute and stamps the corresponding
 * properties using DateTimeImmutable::createFromFormat() before INSERT
 * (createdAt) and before UPDATE (updatedAt).
 *
 * The property names must match the entity's PHP property names, not
 * column names.
 *
 * Usage:
 *   #[Timestampable]
 *   final class Order implements Entity { ... }
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Timestampable
{
    public function __construct(
        public readonly string $createdAtProperty = 'createdAt',
        public readonly string $updatedAtProperty = 'updatedAt',
    ) {}
}

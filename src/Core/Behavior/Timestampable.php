<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

// ── Timestampable ────────────────────────────────────────────────────

/**
 * Opts an entity into TimestampableBehavior: names the properties that
 * receive the current time on INSERT (both) and UPDATE (the updated one).
 *
 * Preconditions: the names are PHP property names, of mutable
 * ?\DateTimeImmutable properties; a name the class lacks is skipped
 * silently.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     #[Entity(table: 'orders'), Timestampable]
 *     final class Order implements Entity { public ?\DateTimeImmutable $createdAt = null; ... }
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Timestampable
{
    public function __construct(
        public readonly string $createdAtProperty = 'createdAt',
        public readonly string $updatedAtProperty = 'updatedAt',
    ) {}
}

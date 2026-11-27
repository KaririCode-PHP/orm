<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

// ── Blameable ────────────────────────────────────────────────────────

/**
 * Marks an entity for automatic createdBy / updatedBy population.
 *
 * BlameableBehavior reads this attribute and stamps the corresponding
 * properties with the current user identifier retrieved from UserContext
 * before INSERT and UPDATE.
 *
 * Usage:
 *   #[Blameable]
 *   final class Invoice implements Entity { ... }
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Blameable
{
    public function __construct(
        public readonly string $createdByProperty = 'createdBy',
        public readonly string $updatedByProperty = 'updatedBy',
    ) {}
}

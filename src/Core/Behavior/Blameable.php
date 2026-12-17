<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

// ── Blameable ────────────────────────────────────────────────────────

/**
 * Opts an entity into BlameableBehavior: names the properties that receive
 * the current user id on INSERT (both) and UPDATE (the updated one).
 *
 * Preconditions: the names are PHP property names, of mutable ?string
 * properties; a name the class lacks is skipped silently.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     #[Entity(table: 'invoices'), Blameable(createdByProperty: 'author')]
 *     final class Invoice implements Entity { public ?string $author = null; ... }
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Blameable
{
    public function __construct(
        public readonly string $createdByProperty = 'createdBy',
        public readonly string $updatedByProperty = 'updatedBy',
    ) {}
}

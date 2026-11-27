<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Version ──────────────────────────────────────────────────────────

/**
 * Marks a property as an optimistic locking version counter.
 *
 * UnitOfWork appends WHERE version = :expected to UPDATE statements and
 * increments the column after each successful write. If the row was modified
 * by a concurrent transaction, the UPDATE affects 0 rows and
 * OptimisticLockException is thrown (ADR-ORM-011 §3).
 *
 * Usage:
 *   #[Version]
 *   public int $version = 0;
 *
 * The property MUST be mutable (not readonly): the UoW increments it in-memory
 * after each UPDATE, and PHP forbids readonly properties from declaring the
 * `= 0` default.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Version
{
    public function __construct(
        public readonly string $column = 'version',
    ) {}
}

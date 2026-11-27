<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── SoftDeletable ────────────────────────────────────────────────────

/**
 * Marks an entity for soft-delete semantics.
 *
 * When present, UnitOfWork converts remove() into
 * UPDATE SET {column} = :timestamp (bound, portable) instead of DELETE.
 * AbstractRepository automatically appends WHERE {column} IS NULL
 * to every SELECT so that deleted rows are invisible by default.
 *
 * Restore and force-delete are available via Session::restore()
 * and Session::forceDelete() (ADR-ORM-010).
 *
 * The soft-delete column property MUST be mutable (not readonly) — the ORM
 * re-stamps it in-memory after the soft-delete/restore UPDATE:
 *
 *   #[Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
 *   public ?\DateTimeImmutable $deletedAt = null;
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SoftDeletable
{
    /**
     * @param list<string> $cascade  PHP property names of hasOne/hasMany relations to
     *                               cascade soft-delete. Each named relation's loaded
     *                               entities are soft-deleted atomically in the same
     *                               flush transaction (ADR-ORM-021 §2).
     *
     * Example:
     *   #[SoftDeletable(cascade: ['posts', 'comments'])]
     *   final class User { ... }
     */
    public function __construct(
        public readonly string $column  = 'deleted_at',
        public readonly string $type    = 'DateTimeImmutable',
        public readonly array  $cascade = [],
    ) {}
}

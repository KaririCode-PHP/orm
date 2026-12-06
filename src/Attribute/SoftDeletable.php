<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── SoftDeletable ────────────────────────────────────────────────────

/**
 * Soft-delete opt-in: remove() becomes an UPDATE that stamps the column
 * instead of a DELETE, and the repositories hide stamped rows.
 *
 * The stamp is a DateTimeImmutable computed in PHP and bound, so it works on
 * SQLite, and the same instant is set on the entity. withTrashed() lifts
 * the IS NULL filter; Session::restore() sets the column back to NULL and
 * Session::forceDelete() issues the DELETE. cascade names properties
 * holding loaded entities (one, or an iterable): those of soft-deletable
 * classes are soft-deleted in the same flush, others are left alone, and
 * nothing is loaded for the purpose. The type argument is not read.
 *
 * Preconditions: the column's property is mutable and nullable, since the
 * ORM writes it after the UPDATE:
 * `#[Column(nullable: true)] public ?\DateTimeImmutable $deletedAt = null;`
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `#[Entity(table: 'users'), SoftDeletable(cascade: ['posts'])]`
 *
 * References: ADR-010; SPEC-001 §3.1, §4.1.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SoftDeletable
{
    /**
     * @param list<string> $cascade  PHP property names of hasOne/hasMany relations to
     *                               cascade soft-delete. Each named relation's loaded
     *                               entities are soft-deleted atomically in the same
     *                               flush transaction (ADR-010).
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

// ── ChangeSet ────────────────────────────────────────────────────────

/**
 * The columns of one entity that differ from its snapshot, each as
 * [original, current], from which UnitOfWork builds a minimal UPDATE.
 *
 * Keys are column names (embedded columns included); currentValues() gives
 * the SET values, all() the pairs AuditableBehavior records.
 *
 * Preconditions: built by SnapshotComparer.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\UnitOfWork\ChangeSet;
 *
 * $changes = new ChangeSet(['email' => ['ana@old.example', 'ana@new.example']]);
 *
 * assert(!$changes->isEmpty());
 * assert($changes->currentValues() === ['email' => 'ana@new.example']);
 * assert($changes->originalValues() === ['email' => 'ana@old.example']);
 * ```
 *
 * References: SPEC-001 §4.2.
 *
 * @api
 */
final class ChangeSet
{
    /** @param array<string, array{0: mixed, 1: mixed}> $changes */
    public function __construct(
        public readonly array $changes,
    ) {}

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    /**
     * Returns only the current (new) values keyed by column name.
     *
     * @return array<string, mixed>
     */
    public function currentValues(): array
    {
        return array_map(static fn(array $pair): mixed => $pair[1], $this->changes);
    }

    /**
     * Returns original values keyed by column name.
     *
     * @return array<string, mixed>
     */
    public function originalValues(): array
    {
        return array_map(static fn(array $pair): mixed => $pair[0], $this->changes);
    }

    /**
     * The full change map: column → [before, after].
     * Used by AuditableBehavior to persist the change log.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public function all(): array
    {
        return $this->changes;
    }
}

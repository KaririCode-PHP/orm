<?php

declare(strict_types=1);

namespace KaririCode\ORM\UnitOfWork;

// ── ChangeSet ────────────────────────────────────────────────────────

/**
 * Immutable diff of changed columns between a snapshot and the current
 * entity state.
 *
 * Contains only the columns that changed — the UnitOfWork generates a
 * minimal UPDATE statement from this, touching only dirty columns.
 *
 * @param array<string, array{0: mixed, 1: mixed}> $changes
 *   Keys: DB column names. Values: [original, current].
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
     * Returns the full change map: column → [before, after].
     * Used by AuditableBehavior to persist the change log.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public function all(): array
    {
        return $this->changes;
    }
}

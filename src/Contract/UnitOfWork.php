<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── UnitOfWork ───────────────────────────────────────────────────────

/**
 * Tracks managed entities and the changes staged for the next flush, which
 * writes them in one transaction.
 *
 * Session exposes it as $unitOfWork for infrastructure (middleware that
 * flushes before a response); application code goes through Session and
 * repositories. flush() computes the dirty set from snapshots, runs the
 * behaviors, writes inserts, updates, removals, force-deletes and restores
 * with the outbox, and keeps the written entities managed (ADR-014).
 *
 * Preconditions: trackManaged() takes the snapshot the hydrator extracted
 * for the entity.
 *
 * Thread-safety: request-scoped state.
 *
 * Side effects: database writes on flush().
 *
 * Example: `if (!$session->unitOfWork->isEmpty()) { $session->flush(); }`
 *
 * References: ADR-003, ADR-014; SPEC-001 §4.1.
 */
interface UnitOfWork
{
    public function scheduleInsert(Entity $entity): void;

    public function scheduleUpdate(Entity $entity): void;

    public function scheduleDelete(Entity $entity): void;

    /**
     * Schedules a hard DELETE bypassing #[SoftDeletable].
     * Used by Session::forceDelete().
     */
    public function scheduleForceDelete(Entity $entity): void;

    /**
     * Schedules UPDATE SET softDeleteColumn = NULL inside the flush transaction.
     * Used by Session::restore(). Atomic with all other pending changes.
     *
     * @throws \KaririCode\ORM\Exception\SoftDeleteException if entity is not soft-deletable
     */
    public function scheduleRestore(Entity $entity): void;

    /**
     * @param array<string, mixed> $snapshot
     */
    public function trackManaged(Entity $entity, array $snapshot): void;

    public function flush(): void;

    public function reset(): void;

    public function isEmpty(): bool;

    /**
     * Returns true when the entity has uncommitted changes relative to its
     * last stored snapshot. Returns false for unmanaged entities.
     */
    public function isDirty(Entity $entity): bool;

    /**
     * Returns a snapshot of all pending operations without executing them.
     *
     * Enables "guarded flush" patterns and test assertions.
     *
     * @return array{
     *   inserts: list<Entity>,
     *   updates: list<Entity>,
     *   deletes: list<Entity>,
     *   restores: list<Entity>,
     *   forceDeletes: list<Entity>
     * }
     */
    public function pendingChanges(): array;
}

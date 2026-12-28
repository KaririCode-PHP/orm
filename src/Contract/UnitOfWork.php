<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Core\UnitOfWork\EntityState;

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
 * postLoad() runs the load lifecycle of a hydrated entity; stateOf() tells
 * whether an entity is new, managed, removed or detached.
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
 *
 * @api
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

    /**
     * Runs what follows the loading of an entity from a row: the behaviors'
     * onPostLoad(), then its #[PostLoad] methods. Repositories and the
     * relation loader call it for every entity they hydrate, after
     * trackManaged(); an entity the IdentityMap already held is not loaded
     * again and gets no second call.
     */
    public function postLoad(Entity $entity): void;

    /** Where the entity stands in this unit of work (EntityState). */
    public function stateOf(Entity $entity): EntityState;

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

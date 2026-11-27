<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── UnitOfWork ───────────────────────────────────────────────────────

/**
 * Contract for the ORM's Unit of Work.
 *
 * Exposed through Session::$unitOfWork for framework-level
 * infrastructure code (e.g. middleware that needs to flush before serialising
 * a response). Application code should not interact with this directly.
 *
 * (ADR-ORM-003 §6)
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

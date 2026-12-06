<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── Session ──────────────────────────────────────────────────────────

/**
 * Central ORM orchestrator contract.
 *
 * Application code interacts with the ORM exclusively through repositories
 * obtained via getRepository(). Direct Session access is reserved
 * for framework-level infrastructure code (ADR-ORM-003 §3).
 *
 * V4.1 additions: restore(), forceDelete(), loadRelations().
 *
 * Lifecycle in daemonised apps (Swoole / RoadRunner / FrankenPHP):
 *   Call resetForRequest() at the start of each request cycle to purge
 *   the IdentityMap and UoW without recreating the connection.
 */
interface Session
{
    /**
     * Returns a typed repository for the given entity class.
     *
     * @template T of Entity
     * @param class-string<T> $entityClass
     * @return Repository<T>
     */
    public function getRepository(string $entityClass): Repository;

    public function persist(Entity $entity): void;

    /**
     * Schedules entity for removal.
     * Respects #[SoftDeletable] — issues UPDATE SET deleted_at instead of DELETE.
     * Use forceDelete() to bypass soft-delete.
     */
    public function remove(Entity $entity): void;

    /**
     * Restores a soft-deleted entity (UPDATE SET deleted_at = NULL).
     *
     * @throws \KaririCode\ORM\Exception\SoftDeleteException if entity is not soft-deletable
     */
    public function restore(Entity $entity): void;

    /**
     * Hard-deletes an entity bypassing #[SoftDeletable].
     */
    public function forceDelete(Entity $entity): void;

    /**
     * Flushes all pending changes in a single atomic transaction.
     *
     * V4.1 flush order:
     *   1. BehaviorRegistry pre-hooks (Timestampable, Blameable)
     *   2. Entity lifecycle callbacks: prePersist / preUpdate / preRemove
     *   3. INSERTs (with version = 0 when #[Version] present)
     *   4. UPDATEs (minimal columns, optimistic locking WHERE version = :v)
     *   5. DELETEs / soft-deletes
     *   6. Domain events → outbox
     *   7. COMMIT
     *   8. Post lifecycle callbacks
     *
     * @throws \KaririCode\ORM\Exception\QueryException when a statement fails; the transaction is rolled back
     * @throws \KaririCode\ORM\Exception\TransactionException when the COMMIT fails
     * @throws \KaririCode\ORM\Exception\OptimisticLockException on version mismatch
     */
    public function flush(): void;

    /**
     * @template R
     * @param callable(): R $operation
     * @return R
     */
    public function transactional(callable $operation): mixed;

    /**
     * Eager-loads the given relations on a set of entities in a single batched query.
     *
     * Prevents N+1: all FKs are collected, a single SELECT … IN (…) is issued,
     * and results are distributed back to each parent entity.
     *
     * @param list<Entity> $entities
     * @param list<string>          $relationNames  PHP property names
     */
    public function loadRelations(array $entities, array $relationNames): void;

    /**
     * Registers an observer for pre/postFlush events.
     * Observers are invoked in registration order.
     */
    public function addFlushListener(FlushListener $listener): void;

    public function removeFlushListener(FlushListener $listener): void;

    /**
     * Sets the active tenant for RLS-enabled entities.
     *
     * Must be called before accessing any #[Entity(rlsEnabled: true)] entity.
     * Typically invoked by authentication middleware at the start of each request.
     */
    public function setTenant(string $tenantId): void;

    public function resetForRequest(): void;

    public UnitOfWork $unitOfWork { get; }

    /**
     * Returns true when the entity has uncommitted changes.
     * Delegates to UnitOfWork::isDirty().
     */
    public function isDirty(Entity $entity): bool;

    /**
     * Returns a snapshot of all pending UoW operations.
     * Delegates to UnitOfWork::pendingChanges().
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

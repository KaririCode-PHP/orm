<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Core\UnitOfWork\EntityState;

// ── Session ──────────────────────────────────────────────────────────

/**
 * The ORM's entry point for one request: repositories, staging of
 * persist, remove, restore and forceDelete, and flush() that writes them in
 * one transaction.
 *
 * transactional() runs an operation and the flush in one transaction.
 * setTenant() activates the tenant for repository reads and for the
 * flush's writes. In a long-running worker resetForRequest() clears the
 * unit of work, the IdentityMap, the tenant and the repository cache, and
 * keeps the connection.
 *
 * Preconditions: one Session per request or job; call setTenant() before
 * using tenant-scoped entities.
 *
 * Thread-safety: request-scoped state; never share one between concurrent
 * requests or coroutines.
 *
 * Side effects: database I/O on flush() and on reads.
 *
 * Example:
 *
 *     $session->setTenant($tenantId);
 *     $session->persist(new Order($id, $customer));
 *     $session->flush();
 *
 * References: ADR-003, ADR-014; SPEC-001 §4, §5.
 *
 * @api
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
     * @throws \KaririCode\ORM\Exception\CyclicDependencyException on a circular foreign key graph
     * @throws \KaririCode\ORM\Exception\TenancyException on a missing or mismatched scope
     * @throws \KaririCode\ORM\Exception\OptimisticLockException on version mismatch
     */
    public function flush(): void;

    /**
     * Runs $operation with this session, flushes and commits in one
     * transaction; rolls back and rethrows when anything fails. What waits
     * for a commit (post-callbacks, postFlush listeners) runs after this
     * COMMIT, never after the rollback.
     *
     * @template R
     * @param callable(self): R $operation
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
     * Activates a tenant: repository reads of tenant-scoped entities and the
     * flush's writes run under it.
     *
     * Call it before using any #[Entity(rlsEnabled: true)] entity.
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
     * New, Managed, Removed or Detached in this session's unit of work.
     * Delegates to UnitOfWork::stateOf().
     */
    public function stateOf(Entity $entity): EntityState;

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

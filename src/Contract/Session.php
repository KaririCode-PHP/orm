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
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 * use KaririCode\ORM\Core\Relation\RelationLoader;
 * use KaririCode\ORM\Core\Repository\RepositoryFactory;
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 * use KaririCode\ORM\Session;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public string $status = 'open';
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $map = new IdentityMap();
 * $comparer = new SnapshotComparer($hydrator);
 * $uow = new UnitOfWork(
 *     $db, $metadata, $map, $hydrator, $comparer, new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $loader = (new RelationLoader($metadata, $hydrator, $map, $db))->withUnitOfWork($uow);
 * $tenants = new TenantConnectionFactory($db, $context = new TenantContext());
 * $repositories = new RepositoryFactory($tenants, $metadata, $hydrator, $map, $uow, $loader);
 * $session = new Session($db, $uow, $map, $repositories, $context, $loader);
 *
 * $order = new Order();
 * $order->id = 1;
 * $session->persist($order);
 * $session->flush();
 *
 * assert($db->fetchOne('SELECT status FROM orders WHERE id = 1') === ['status' => 'open']);
 * ```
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

    /**
     * Schedules an INSERT, or an UPDATE of what changed when the entity has a
     * row, and takes back a removal that is not flushed. An entity whose row a
     * flush deleted gets another, mostly with another id when the database
     * generates it. One that a soft delete marked has its row still, and stays
     * deleted until restore().
     *
     * @throws \KaririCode\ORM\Exception\HydrationException when the database would generate an id that is readonly and set already
     */
    public function persist(Entity $entity): void;

    /**
     * Schedules entity for removal.
     * Respects #[SoftDeletable] — issues UPDATE SET deleted_at instead of DELETE.
     * Use forceDelete() to bypass soft-delete.
     */
    public function remove(Entity $entity): void;

    /**
     * Restores a soft-deleted entity (UPDATE SET deleted_at = NULL). What
     * changed in it since its removal is written by the same flush, unless the
     * session never read its row.
     *
     * @throws \KaririCode\ORM\Exception\SoftDeleteException if entity is not soft-deletable
     * @throws \KaririCode\ORM\Exception\EntityNotFoundException if a flush deleted its row: persist() gives it another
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
     * @throws \KaririCode\ORM\Exception\CyclicDependencyException when inserts, or removals, refer to each other in a circle
     * @throws \KaririCode\ORM\Exception\NewEntityNotPersistedException when a relation that does not cascade holds an entity without a row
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

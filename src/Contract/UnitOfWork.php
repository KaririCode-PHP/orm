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
 * use KaririCode\ORM\Core\Tenancy\TenantContext;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public string $status = 'open';
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $map = new IdentityMap();
 * $comparer = new SnapshotComparer($hydrator);
 * $uow = new UnitOfWork(
 *     $db, $metadata, $map, $hydrator, $comparer, new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $loader = (new RelationLoader($metadata, $hydrator, $map, $db))->withUnitOfWork($uow);
 * $tenants = new TenantConnectionFactory($db, $context = new TenantContext());
 *
 * $order = new Order();
 * $order->id = 1;
 * $uow->scheduleInsert($order);
 *
 * assert(!$uow->isEmpty() && $uow->pendingChanges()['inserts'] === [$order]);
 * ```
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
     * @throws \KaririCode\ORM\Exception\EntityNotFoundException if a flush deleted its row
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

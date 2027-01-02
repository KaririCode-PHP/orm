<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Core\Connection\TransactionRollback;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\EntityNotFoundByIdException;
use KaririCode\ORM\Exception\EntityNotSoftDeletableException;
use KaririCode\ORM\Exception\PropertyNotWritableException;
use Psr\Clock\ClockInterface;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Contract\AggregateRoot;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\DomainEvent;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\KeyedCommitCallbacks;
use KaririCode\ORM\Contract\TransactionalAggregateRoot;
use KaririCode\ORM\Contract\UnitOfWork as UnitOfWorkContract;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Exception\ReadOnlyException;
use KaririCode\ORM\Core\Flush\FlushListenerRegistry;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Outbox\OutboxEnvelope;
use KaririCode\ORM\Core\Relation\ReferenceTracker;
use KaririCode\ORM\Exception\BatchInsertMismatchException;

// ── UnitOfWork ───────────────────────────────────────────────────────

/**
 * Tracks managed entities and staged changes, and flush() writes them in
 * one transaction: the Unit of Work pattern.
 *
 * flush() computes the dirty set from snapshots first; nothing to write
 * means no transaction. Then: behaviors (pre-persist, pre-update, dirty
 * entities only) → preFlush listeners → BEGIN → prePersist, preUpdate and
 * preRemove callbacks → INSERTs → UPDATEs of the changed columns, guarded
 * by #[Version] and audited by #[Auditable] → removals (soft or hard) →
 * force-deletes → restores → the drained domain events into the outbox →
 * COMMIT. On success written entities stay managed with fresh snapshots
 * and removed ones are forgotten (ADR-014); on failure the transaction
 * rolls back and the unit of work and IdentityMap are cleared. After the
 * outermost commit (DatabaseConnection::afterCommit(): at once for a flush
 * of its own, after the outer COMMIT inside Session::transactional(), never
 * after a rollback): the cached rows of changed and removed #[Cacheable]
 * entities are evicted, then the postPersist, postUpdate and postRemove
 * callbacks and the postFlush listeners run, the latter with the domain
 * events the flush wrote.
 *
 * Preconditions: the schedule methods take entities of mapped classes;
 * readOnly entities throw ReadOnlyException when staged and are skipped by
 * the dirty check, so they are never written.
 *
 * Thread-safety: one per request; never shared across requests or
 * coroutines.
 *
 * Side effects: database writes, outbox rows, audit rows.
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
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Outbox\OutboxWriter;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 * use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 7;
 *     #[Column] public string $status = 'open';
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $unitOfWork = new UnitOfWork(
 *     $db, new MetadataRegistry(new AttributeReader()), new IdentityMap(), $hydrator,
 *     new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
 * );
 *
 * $order = new Order();
 * $unitOfWork->scheduleInsert($order);
 * $unitOfWork->flush();
 * $order->status = 'shipped';   // a managed entity: the next flush updates it
 * $unitOfWork->flush();
 *
 * assert($db->fetchOne('SELECT status FROM orders WHERE id = 7') === ['status' => 'shipped']);
 * ```
 *
 * References: Fowler, PoEAA, Unit of Work; ADR-002, ADR-010, ADR-011, ADR-014; SPEC-001 §4.1.
 *
 * @phpstan-type FlushWork array{inserts: array<int, Entity>, updates: array<int, Entity>, deletes: array<int, Entity>, restores: array<int, Entity>, forceDeletes: array<int, Entity>}
 * @phpstan-type FlushChanges array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>}
 * @psalm-type FlushWork = array{inserts: array<int, Entity>, updates: array<int, Entity>, deletes: array<int, Entity>, restores: array<int, Entity>, forceDeletes: array<int, Entity>}
 * @psalm-type FlushChanges = array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>}
 *
 * @api
 */
final class UnitOfWork implements UnitOfWorkContract, ReferenceTracker
{
    /** @var array<int, Entity> keyed by spl_object_id */
    private array $newEntities = [];

    /** @var array<int, Entity> keyed by spl_object_id */
    private array $managedEntities = [];

    /** @var array<int, Entity> keyed by spl_object_id */
    private array $removedEntities = [];

    /** @var array<int, Entity> keyed by spl_object_id */
    private array $forceDeleteEntities = [];

    /** @var array<int, Entity> keyed by spl_object_id */
    private array $restoreEntities = [];

    /** Sequence ids and their reserved blocks, made on the first sequence-strategy insert. */
    private ?SequenceGenerator $sequences = null;

    /** Cascades, foreign keys from references and the insert order; see cascade(). */
    private ?RelationCascade $cascade = null;

    /** @var array<int, true> entities whose cascaded removal is under way, so a cycle ends */
    private array $removing = [];

    /** @var array<int, true> removed entities that had no row yet: taken back, they are new again */
    private array $removedNew = [];

    /** @var array<int, array<int, true>> entity that only cascades removed → the entities whose removal reached it */
    private array $removedWith = [];

    /** @var array<int, Entity> keyed by spl_object_id, those that the soft deletes of the running flush reached by their cascade */
    private array $softDeletedWith = [];

    /**
     * Original DB-row snapshots for dirty detection.
     * @var array<int, array<string, mixed>>
     */
    private array $snapshots = [];

    public function __construct(
        private readonly DatabaseConnection             $connection,
        private readonly MetadataRegistry       $metadata,
        private readonly IdentityMap            $identityMap,
        private readonly ReadonlyHydrator       $hydrator,
        private readonly SnapshotComparer       $comparer,
        private readonly OutboxWriter           $outbox,
        private readonly BehaviorRegistry       $behaviors,
        private readonly FlushListenerRegistry  $flushListeners = new FlushListenerRegistry(),
        private readonly EntityCache            $cache = new NullCache(),
        private readonly ClockInterface         $clock = new UtcClock(),
    ) {}

    public function addFlushListener(\KaririCode\ORM\Contract\FlushListener $listener): void
    {
        $this->flushListeners->register($listener);
    }

    public function removeFlushListener(\KaririCode\ORM\Contract\FlushListener $listener): void
    {
        $this->flushListeners->deregister($listener);
    }

    // ── Registration ─────────────────────────────────────────────────────

    #[\Override]
    public function scheduleInsert(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        if ($meta->rlsEnabled) {
            $this->identityMap->requireTenant();
        }
        $oid = spl_object_id($entity);
        // A reference not read yet stands for a row, which this reads
        (new \ReflectionClass($entity))->initializeLazyObject($entity);
        $this->unmark($entity, $meta);
        $this->takeBackRemoval($entity);
        $this->manageMarked($entity);
        // One that was read or flushed has a row, also when its removal was taken back: it is updated, not inserted again
        if (!isset($this->snapshots[$oid])) {
            self::assertTakesGeneratedId($entity, $meta);
            // A sequence id is taken now, so the entity has it before the flush
            $this->sequences ??= new SequenceGenerator($this->connection);
            $this->sequences->assign(metadata: $meta, entity: $entity);
            $this->newEntities[$oid] = $entity;
            unset($this->restoreEntities[$oid]);
            $this->cascade()->ids->schedule($entity);
            $this->cascade()->claimAll($entity);
        }
        // Marked new first, so a relation back to it ends the walk
        $this->cascade()->persistFrom(entity: $entity, isNew: $this->isUnknown(...), persist: $this->persistHeld(...));
    }

    #[\Override]
    public function scheduleUpdate(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        $this->takeBackRemoval($entity);
        $this->manageMarked($entity);
        $oid = spl_object_id($entity);
        if (isset($this->newEntities[$oid])) {
            return;
        }
        if ($this->hasNoRow($entity)) {
            $this->scheduleInsert($entity);

            return;
        }
        $this->managedEntities[$oid] = $entity;
    }

    #[\Override]
    public function scheduleDelete(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        $this->removeCascading(entity: $entity, remove: $this->scheduleDelete(...), spares: $this->isMarkedAlready(...));
        $oid = $this->markRemoved($entity);
        $this->removedEntities[$oid] = $entity;
        unset($this->newEntities[$oid], $this->managedEntities[$oid], $this->forceDeleteEntities[$oid], $this->restoreEntities[$oid]);
    }

    /**
     * Schedules a hard DELETE regardless of #[SoftDeletable].
     * Used by Session::forceDelete().
     */
    #[\Override]
    public function scheduleForceDelete(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        $this->removeCascading(entity: $entity, remove: $this->scheduleForceDelete(...), spares: static fn(Entity $related): bool => false);
        $oid = $this->markRemoved($entity);
        $this->forceDeleteEntities[$oid] = $entity;
        unset($this->newEntities[$oid], $this->managedEntities[$oid], $this->removedEntities[$oid], $this->restoreEntities[$oid]);
    }

    /**
     * Schedules UPDATE SET softDeleteColumn = NULL for a soft-deleted entity.
     * Used by Session::restore(). Runs inside the flush transaction —
     * atomic with all other pending changes (ADR-010).
     *
     * @throws \KaririCode\ORM\Exception\SoftDeleteException if entity is not soft-deletable
     * @throws EntityNotFoundByIdException if an earlier flush deleted its row: persist() gives it another
     */
    #[\Override]
    public function scheduleRestore(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        if (!$meta->isSoftDeletable()) {
            throw EntityNotSoftDeletableException::on($entity::class);
        }
        $this->takeBackRemoval($entity);
        if ($this->isGone($entity)) {
            throw EntityNotFoundByIdException::forId($entity::class, $meta->extractIdentity($this->hydrator->extract($meta, $entity)));
        }
        // One whose row was never read is only restored: what else it holds may be older than that row
        if ($this->cascade()->ids->markedRow($entity) !== []) {
            $this->manageMarked($entity);
        }
        $this->restoreEntities[spl_object_id($entity)] = $entity;
    }

    /** @param array<string, mixed> $snapshot */
    #[\Override]
    public function trackManaged(Entity $entity, array $snapshot): void
    {
        $oid = spl_object_id($entity);
        $this->managedEntities[$oid] = $entity;
        $this->snapshots[$oid]       = $snapshot;
        $this->cascade?->ids->back($entity);
        $this->cascade?->keys->noteRow($entity);
    }

    /**
     * Notes what a belongs_to of $entity holds as loaded, so a flush knows a
     * reference that changed from one that was only read.
     *
     * @internal called by the RelationLoader
     */
    #[\Override]
    public function trackReference(Entity $entity, string $property): void
    {
        $this->cascade()->keys->trackReference($entity, $property);
    }

    /**
     * Notes the id of a ghost, so a foreign key takes it without reading the row.
     *
     * @internal called by the RelationLoader
     */
    #[\Override]
    public function trackGhost(Entity $ghost, mixed $id): void
    {
        $this->cascade()->ids->trackGhost($ghost, $id);
    }

    /**
     * Manages an entity again that a soft delete marked, as a read gives it: a change to it is written, like one to any
     * other entity that was read. Not one whose row this session never read, which would be written whole.
     *
     * @internal called by the RelationLoader and the repositories
     */
    #[\Override]
    public function trackKnown(Entity $entity): void
    {
        $row = $this->cascade?->ids->markedRow($entity) ?? [];
        if ($row !== []) {
            $this->manageMarked($entity);
        }
    }

    /** Behaviors first, then the entity's #[PostLoad] methods, the order flush() uses for the pre-events. */
    #[\Override]
    public function postLoad(Entity $entity): void
    {
        $this->behaviors->runPostLoad($entity, $this->metadata->get($entity::class));
        $this->fireCallbacks($entity, 'postLoad');
    }

    #[\Override]
    public function stateOf(Entity $entity): EntityState
    {
        $oid = spl_object_id($entity);

        return match (true) {
            isset($this->newEntities[$oid]) => EntityState::New,
            isset($this->removedEntities[$oid]), isset($this->forceDeleteEntities[$oid]) => EntityState::Removed,
            isset($this->managedEntities[$oid]), isset($this->restoreEntities[$oid]) => EntityState::Managed,
            default => EntityState::Detached,
        };
    }

    // ── Flush ────────────────────────────────────────────────────────────

    #[\Override]
    public function flush(): void
    {
        $telemetry = $this->identityMap->telemetry;
        if ($telemetry === null) {
            $this->flushPending();
            return;
        }
        $start = hrtime(true);
        try {
            $this->flushPending();
        } finally {
            $telemetry->record('orm.flush', (hrtime(true) - $start) / 1_000_000);
        }
    }

    /**
     * Aggregates can emit events without changing a mapped property.
     * @param FlushWork|null $work
     * @return list<\KaririCode\ORM\Contract\DomainEvent>
     */
    private function unchangedEvents(?array $work, bool $transactionalOnly): array
    {
        $events = [];
        foreach ($this->managedEntities as $oid => $entity) {
            if (!$entity instanceof AggregateRoot || ($entity instanceof TransactionalAggregateRoot) !== $transactionalOnly) {
                continue;
            }
            if (self::aggregateWillBeWritten($work, $oid)) {
                continue;
            }
            $meta = $this->metadata->get($entity::class);
            if ($meta->rlsEnabled && ($this->snapshots[$oid]['tenant_id'] ?? null) !== $this->identityMap->requireTenant()) {
                throw TenantBoundaryException::entityOfAnotherTenant();
            }
            array_push($events, ...$this->drainEvents($entity));
        }

        return $events;
    }

    /** @param FlushWork|null $work */
    private static function aggregateWillBeWritten(?array $work, int $oid): bool
    {
        return isset($work['updates'][$oid]) || isset($work['restores'][$oid])
            || isset($work['deletes'][$oid]) || isset($work['forceDeletes'][$oid]);
    }

    private function hasPendingTransactionalEvents(): bool
    {
        return array_any(
            $this->managedEntities,
            fn(Entity $entity): bool => $entity instanceof TransactionalAggregateRoot
                && array_any(
                    $entity->pendingDomainEvents(),
                    fn(DomainEvent $event): bool => !$this->eventIsStaged($event),
                ),
        );
    }

    private function flushPending(): void
    {
        $work = $this->pendingWork();

        // Legacy aggregates can only report pending events by draining them.
        // Keep that contract, but never let an empty legacy flush fire listeners.
        $legacy = $this->unchangedEvents($work, transactionalOnly: false);
        if ($work === null && $legacy === [] && !$this->hasPendingTransactionalEvents()) {
            return;
        }
        $work ??= ['inserts' => [], 'updates' => [], 'deletes' => [], 'restores' => [], 'forceDeletes' => []];

        $changes   = self::changesOf($work);
        $stale     = [];
        $committed = false;

        $this->softDeletedWith = [];

        try {
            // 1–2: Behaviors (Timestampable, Blameable, …) — outside TX, dirty-only
            $this->runBehaviors($work);

            // preFlush observers — after behavior hooks, before TX (SPEC-001 §4.1)
            $this->flushListeners->firePreFlush($changes);

            $events    = $this->writeInTransaction($work, $legacy);
            $stale     = $this->staleRows($work);
            $committed = true;
        } finally {
            if ($committed) {
                $this->commitState($work);
            } else {
                $this->discardFailedFlush();
            }
        }

        // 9: after the outermost COMMIT (at once when this flush's is the outermost; never
        // when an enclosing transaction rolls back), so no observer sees uncommitted rows
        $this->connection->afterCommit(function () use ($work, $changes, $events, $stale): void {
            /** @var mixed $id */
            foreach ($stale as [$class, $id]) {
                $this->cache->invalidate($class, $id);
            }
            $this->fireCallbacksFor($work['inserts'], 'postPersist');
            $this->fireCallbacksFor($work['updates'], 'postUpdate');
            $this->fireCallbacksFor($work['deletes'], 'postRemove');
            $this->flushListeners->firePostFlush([...$changes, 'events' => $events]);
        });
    }

    /**
     * The entities a flush writes, keyed by spl_object_id, or null when there is
     * nothing to write.
     *
     * The dirty set is computed BEFORE behaviors run. Behaviors such as
     * Timestampable stamp updatedAt; running them on every managed entity would
     * make untouched entities dirty (write amplification, wrong audit
     * timestamps, spurious version bumps → OptimisticLockException for
     * concurrent writers). Only entities with real changes are updated.
     *
     * An entity whose foreign key waits for the id of an insert of this flush
     * counts as dirty: executeWrites() gives it the key.
     *
     * @return FlushWork|null
     */
    private function pendingWork(): ?array
    {
        // Also when nothing is managed: what is away may have let something go
        $this->cascade?->forgetLetGo();
        if ($this->isEmpty()) {
            return null;
        }

        // Persistence by reachability: new entities added to cascading relations since
        // persist(), then the foreign keys of moved references, before the dirty check
        $cascade = $this->cascade();
        $cascade->forgetParents($this->newEntities, $this->losesItsRow(...));
        // One that its removal only marks persists nothing more, but gives its key, if no other parent does
        foreach (array_filter($this->removedEntities, $this->isMarked(...)) as $entity) {
            $cascade->persistFrom(entity: $entity, isNew: static fn(Entity $related): bool => false, persist: $this->scheduleInsert(...));
        }
        foreach ([...$this->newEntities, ...$this->managedEntities] as $entity) {
            $cascade->persistFrom(entity: $entity, isNew: $this->isUnknown(...), persist: $this->persistHeld(...));
        }
        // Once all are known: one that no cascade of its own reaches may be reached by another's
        foreach ([...$this->newEntities, ...$this->managedEntities] as $entity) {
            $cascade->assertNothingNewIsLeftBehind(entity: $entity, isNew: fn(Entity $related): bool => $this->isUnknown($related) && !$this->canBeRow($related));
        }
        $cascade->ids->expect($this->newEntities);
        $waiting = $this->syncManagedKeys();

        $work = [
            'inserts'      => $this->newEntities,
            'updates'      => $this->collectDirtyEntities($waiting),
            'deletes'      => $this->removedEntities,
            'restores'     => $this->restoreEntities,
            'forceDeletes' => $this->forceDeleteEntities,
        ];

        if (array_filter($work) === []) {
            $cascade->forget();

            return null;
        }

        return $work;
    }

    /** @return array<int, true> by spl_object_id, the managed entities with a key that waits for an insert of this flush, or that the row has to be given again */
    private function syncManagedKeys(): array
    {
        $waiting = [];
        $cascade = $this->cascade();
        foreach ($this->managedEntities as $oid => $entity) {
            $givers = $cascade->syncForeignKeys($entity, $this->snapshots[$oid] ?? []);
            if (array_any($givers, fn(Entity $giver): bool => isset($this->newEntities[spl_object_id($giver)])) || $cascade->keys->keysToWrite($entity) !== []) {
                $waiting[$oid] = true;
            }
        }

        return $waiting;
    }

    /**
     * @param FlushWork $work
     * @return FlushChanges
     */
    private static function changesOf(array $work): array
    {
        return [
            'inserts'      => array_values($work['inserts']),
            'updates'      => array_values($work['updates']),
            'deletes'      => array_values($work['deletes']),
            'restores'     => array_values($work['restores']),
            'forceDeletes' => array_values($work['forceDeletes']),
        ];
    }

    /** @param FlushWork $work */
    private function runBehaviors(array $work): void
    {
        foreach ($work['inserts'] as $entity) {
            $this->behaviors->runPrePersist($entity, $this->metadata->get($entity::class));
        }
        foreach ($work['updates'] as $entity) {
            $this->behaviors->runPreUpdate($entity, $this->metadata->get($entity::class));
        }
    }

    /**
     * Steps 3–7 inside one transaction: pre-callbacks, the writes and the
     * outbox rows commit or roll back together.
     *
     * @param FlushWork $work
     * @param list<\KaririCode\ORM\Contract\DomainEvent> $legacy
     * @return list<\KaririCode\ORM\Contract\DomainEvent> the events written to the outbox
     */
    private function writeInTransaction(array $work, array $legacy): array
    {
        foreach ($work as $group) {
            foreach ($group as $entity) {
                if ($this->metadata->get($entity::class)->rlsEnabled) {
                    $this->connection->setTenantId($this->identityMap->requireTenant());
                    break 2;
                }
            }
        }
        $this->connection->beginTransaction();

        try {
            // 3: Entity lifecycle callbacks
            $this->fireCallbacksFor($work['inserts'], 'prePersist');
            $this->fireCallbacksFor($work['updates'], 'preUpdate');
            $this->fireCallbacksFor($work['deletes'], 'preRemove');

            // 4–6: the writes; 7: outbox — same transaction as the entity changes
            $events = [...$this->executeWrites($work), ...$legacy, ...$this->unchangedEvents($work, transactionalOnly: true)];
            $this->outbox->writeAll($this->connection, $events);
            $this->invalidateManagedWritesOnDiscard($work);
            $this->connection->commit();

            return $events;
        } catch (\Throwable $e) {
            TransactionRollback::afterFailure($this->connection, $e);
            throw $e;
        }
    }

    /** @param FlushWork $work */
    private function invalidateManagedWritesOnDiscard(array $work): void
    {
        if ($this->connection instanceof KeyedCommitCallbacks
            && array_any($work, static fn(array $entities): bool => $entities !== [])) {
            $this->connection->onTransactionDiscard('orm.uow:' . spl_object_id($this), $this->discardFailedFlush(...));
        }
    }

    /**
     * INSERTs, UPDATEs (keys and change set recomputed after the inserts,
     * behaviors and callbacks), DELETEs and soft-deletes, force-deletes and
     * restores, in that order.
     *
     * @param FlushWork $work
     * @return list<\KaririCode\ORM\Contract\DomainEvent> the events the written entities recorded
     */
    private function executeWrites(array $work): array
    {
        $events = [];

        // Parents and referenced entities first: their ids become the others' foreign keys
        $inserts = $this->batchInserts($work['inserts']);
        foreach ($this->cascade()->commitOrder($inserts) as $entity) {
            $this->executeInsert($entity);
            array_push($events, ...$this->drainEvents($entity));
        }

        foreach ($this->cascade()->updateOrder($work['updates']) as $oid => $entity) {
            // The inserts gave their ids, and a callback may have changed a reference
            $this->cascade()->syncForeignKeys($entity, $this->snapshots[$oid] ?? []);
            foreach ($this->cascade()->keys->keysToWrite($entity) as $column) {
                unset($this->snapshots[$oid][$column]);
            }
            $changeSet = $this->comparer->compare(
                metadata: $this->metadata->get($entity::class),
                entity: $entity,
                snapshot: $this->snapshots[$oid] ?? [],
            );
            if (!$changeSet->isEmpty()) {
                $this->cascade()->keys->noteKeys($entity, array_keys($changeSet->changes));
                $this->executeUpdate($entity, $changeSet);
            }
            array_push($events, ...$this->drainEvents($entity));
        }

        foreach ($this->cascade()->removalOrder($work['deletes'] + $work['forceDeletes']) as $oid => $entity) {
            if (isset($work['forceDeletes'][$oid])) {
                $this->executeDelete($entity);
            } else {
                $this->executeRemove($entity);
            }
            array_push($events, ...$this->drainEvents($entity));
        }

        // Restores: UPDATE SET softDeleteColumn = NULL
        foreach ($work['restores'] as $entity) {
            $this->executeRestore($entity);
            array_push($events, ...$this->drainEvents($entity));
        }

        return $events;
    }

    /**
     * Managed entities whose persisted columns differ from their snapshot, or
     * will once the inserts have given the ids that they wait for.
     *
     * @param array<int, true> $waiting keyed by spl_object_id
     * @return array<int, Entity> keyed by spl_object_id
     */
    private function collectDirtyEntities(array $waiting): array
    {
        $dirty = [];
        foreach ($this->managedEntities as $oid => $entity) {
            $meta = $this->metadata->get($entity::class);
            // A read-only entity is never written, whatever changed in memory
            if ($meta->readOnly) {
                continue;
            }
            $changeSet = $this->comparer->compare(
                metadata: $meta,
                entity: $entity,
                snapshot: $this->snapshots[$oid] ?? [],
            );
            if (isset($waiting[$oid]) || !$changeSet->isEmpty()) {
                $dirty[$oid] = $entity;
            }
        }
        return $dirty;
    }

    /**
     * Aligns the UoW with the database after a successful COMMIT.
     *
     * Mirrors Doctrine's post-flush state: inserted, updated and restored
     * entities stay MANAGED with a snapshot of what was persisted, so the next
     * flush only sees later changes; removed and force-deleted entities stop
     * being tracked. Entities scheduled while this flush was running (e.g. by a
     * callback) are left queued for the next flush.
     *
     * @param FlushWork $work
     */
    private function commitState(array $work): void
    {
        // The cascading parents served this flush's foreign keys; later changes are the entities' own
        $this->cascade?->forget();
        // A new one that the cascade of a soft delete reached is removed like the others
        $removed = $work['deletes'] + $work['forceDeletes'] + array_filter($this->softDeletedWith, $this->hasNoRow(...));
        $marked  = array_map(fn(Entity $entity): array => $this->rowOf($entity) ?? [], array_filter($work['deletes'], $this->isMarked(...)));
        foreach ($removed as $oid => $_) {
            unset($this->managedEntities[$oid], $this->snapshots[$oid], $this->removedNew[$oid], $this->removedWith[$oid]);
        }

        foreach ($work['inserts'] + $work['updates'] + $work['restores'] as $oid => $entity) {
            $this->managedEntities[$oid] = $entity;
            if (!isset($work['inserts'][$oid], $this->snapshots[$oid])) {
                $this->snapshots[$oid] = $this->hydrator->extract($this->metadata->get($entity::class), $entity);
            }
        }

        $this->newEntities         = array_diff_key($this->newEntities, $work['inserts']);
        $this->removedEntities     = array_diff_key($this->removedEntities, $work['deletes']);
        $this->forceDeleteEntities = array_diff_key($this->forceDeleteEntities, $work['forceDeletes']);
        $this->restoreEntities     = array_diff_key($this->restoreEntities, $work['restores']);
        if ($removed !== []) {
            $this->cascade()->leaveBehind(removed: $removed, marked: $marked, holders: [...$this->newEntities, ...$this->managedEntities]);
        }
    }

    /** Whether remove() leaves the entity with its row, marked as deleted. */
    private function isMarked(Entity $entity): bool
    {
        return $this->metadata->get($entity::class)->isSoftDeletable() && !$this->hasNoRow($entity);
    }

    /** Whether the flush deletes the row of the entity. */
    private function losesItsRow(Entity $entity): bool
    {
        $oid = spl_object_id($entity);

        return !$this->hasNoRow($entity)
            && (isset($this->forceDeleteEntities[$oid]) || (isset($this->removedEntities[$oid]) && !$this->isMarked($entity)));
    }

    /**
     * After a failed flush the transaction was rolled back but in-memory
     * entities may already carry changes the database rejected (behavior
     * stamps, bumped versions, identity values from lastInsertId()). Like
     * Doctrine closing its Session, the UoW and the identity map are
     * cleared so the next find() reloads authoritative state. Instances held
     * by the caller are detached and must be reloaded before retrying.
     */
    private function discardFailedFlush(): void
    {
        $this->reset();
        $this->identityMap->reset();
    }

    // ── Reset ────────────────────────────────────────────────────────────

    #[\Override]
    public function reset(): void
    {
        $this->newEntities          = [];
        $this->managedEntities      = [];
        $this->removedEntities      = [];
        $this->forceDeleteEntities  = [];
        $this->restoreEntities      = [];
        $this->snapshots            = [];
        $this->sequences = null;
        $this->removing = [];
        $this->removedNew = [];
        $this->removedWith = [];
        $this->softDeletedWith = [];
        $this->cascade = null;
    }

    #[\Override]
    public function isEmpty(): bool
    {
        return $this->newEntities         === []
            && $this->managedEntities     === []
            && $this->removedEntities     === []
            && $this->forceDeleteEntities === []
            && $this->restoreEntities     === [];
    }

    #[\Override]
    public function isDirty(Entity $entity): bool
    {
        $oid = spl_object_id($entity);

        // Unmanaged entity — not tracked, cannot be dirty in UoW terms
        if (!isset($this->managedEntities[$oid])) {
            return false;
        }

        $meta      = $this->metadata->get($entity::class);
        $changeSet = $this->comparer->compare(metadata: $meta, entity: $entity, snapshot: $this->snapshots[$oid] ?? []);

        return !$changeSet->isEmpty();
    }

    #[\Override]
    public function pendingChanges(): array
    {
        $updates = [];
        foreach ($this->managedEntities as $oid => $entity) {
            $meta      = $this->metadata->get($entity::class);
            $changeSet = $this->comparer->compare(metadata: $meta, entity: $entity, snapshot: $this->snapshots[$oid] ?? []);
            if (!$changeSet->isEmpty()) {
                $updates[] = $entity;
            }
        }

        return [
            'inserts'      => array_values($this->newEntities),
            'updates'      => $updates,
            'deletes'      => array_values($this->removedEntities),
            'restores'     => array_values($this->restoreEntities),
            'forceDeletes' => array_values($this->forceDeleteEntities),
        ];
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param list<string> $colNames
     */
    private function guardInsert(ClassMetadata $meta, array $row, array $colNames): void
    {
        if ($meta->rlsEnabled && !in_array(needle: 'tenant_id', haystack: $colNames, strict: true)) {
            throw TenantBoundaryException::tenantColumnUnmapped();
        }
        if ($meta->rlsEnabled && ($row['tenant_id'] ?? null) !== $this->identityMap->requireTenant()) {
            throw TenantBoundaryException::insertForAnotherTenant();
        }
    }

    /**
     * The id that the database generates is written after the INSERT, and a readonly property only once: an entity that
     * has one already cannot get another row. Refused before anything is scheduled.
     */
    private static function assertTakesGeneratedId(Entity $entity, ClassMetadata $meta): void
    {
        if ($meta->isCompositePk() || $meta->idColumn->idStrategy !== 'identity') {
            return;
        }
        $id = new \ReflectionProperty($entity, $meta->idColumn->propertyName);
        if ($id->isReadOnly() && $id->isInitialized($entity)) {
            throw PropertyNotWritableException::withGeneratedId(class: $entity::class, property: $id->getName());
        }
    }

    /**
     * Consume homogeneous assigned-id value entities as one batch. A mixed
     * graph or an aggregate always takes the normal event-aware path.
     *
     * @param array<int, Entity> $inserts
     * @return array<int, Entity> remaining individual writes
     */
    private function batchInserts(array $inserts): array
    {
        if (count($inserts) < 2) {
            return $inserts;
        }
        $first = $inserts[array_key_first($inserts)];
        $meta = $this->metadata->get($first::class);
        if (!$meta->throughConstructor || $meta->rlsEnabled || $first instanceof AggregateRoot || $meta->discriminator !== null) {
            return $inserts;
        }
        foreach ($inserts as $entity) {
            if ($entity::class !== $first::class) {
                return $inserts;
            }
        }
        $bulk = new \KaririCode\ORM\Core\Bulk\BulkOperator(connection: $this->connection, metadata: $this->metadata, hydrator: $this->hydrator);
        $size = max(1, intdiv(900, max(1, count($meta->insertableColumns()))));
        if ($bulk->insert(array_values($inserts), $size) !== count($inserts)) {
            throw BatchInsertMismatchException::rowsMissing();
        }
        foreach ($inserts as $oid => $entity) {
            $row = $this->hydrator->extract($meta, $entity);
            $this->cascade()->ids->insert($entity);
            $this->snapshots[$oid] = $row;
            $this->storeIdentity(meta: $meta, identity: $meta->extractIdentity($row), entity: $entity);
        }

        return [];
    }

    private function executeInsert(Entity $entity): void
    {
        $this->cascade()->syncForeignKeys($entity);
        $meta     = $this->metadata->get($entity::class);
        $row      = $this->hydrator->extract($meta, $entity);
        $colNames = [
            ...array_map(static fn(ColumnMetadata $c): string => $c->columnName, $meta->insertableColumns()),
            ...$this->hydrator->embeddedColumnNames($meta),
        ];

        $this->guardInsert(meta: $meta, row: $row, colNames: $colNames);
        $params   = array_map(static fn(string $name): string => ':' . $name, $colNames);
        $bindings = array_combine(
            $colNames,
            array_map(static fn(string $name): mixed => $row[$name] ?? null, $colNames),
        );

        // A single-table hierarchy's row carries its class's discriminator value
        if ($meta->discriminator !== null) {
            $colNames[] = $meta->discriminator->column;
            $params[]   = ':__discriminator';
            $bindings['__discriminator'] = $meta->discriminator->resolveValue($meta->class)
                ?? throw \KaririCode\ORM\Exception\InvalidDiscriminatorMapException::atKey(class: $meta->class, key: $meta->discriminator->column);
        }

        // Include version = 0 on INSERT when optimistic locking is enabled and
        // the version is not a mapped column of its own
        if ($meta->versionColumn !== null && !in_array(needle: $meta->versionColumn, haystack: $colNames, strict: true)) {
            $colNames[] = $meta->versionColumn;
            $params[]   = ':__version_init';
            $bindings['__version_init'] = 0;
            self::startVersion($entity, $meta);
        }

        $values = $colNames === [] ? $this->noValues() : sprintf('(%s) VALUES (%s)', implode(', ', $colNames), implode(', ', $params));
        $this->connection->execute("INSERT INTO {$meta->qualifiedTable()} {$values}", $bindings);

        $this->storeInsertedIdentity(meta: $meta, entity: $entity, bindings: $bindings);
    }

    /** What an INSERT says for a row whose id the database generates and that has no other column to fill. */
    private function noValues(): string
    {
        return $this->connection->driverName() === 'mysql' ? '() VALUES ()' : 'DEFAULT VALUES';
    }

    /**
     * Registers an inserted entity in the IdentityMap.
     *
     * For DB-generated identity PKs (#[Id(strategy: 'identity')]), the value is
     * assigned by the database, not the application. It is read back via
     * lastInsertId() and stamped on the entity — otherwise the entity keeps its
     * default ID and is never registered in the IdentityMap.
     *
     * @param array<string, mixed> $bindings the INSERT bindings, keyed by column
     */
    private function storeInsertedIdentity(ClassMetadata $meta, Entity $entity, array $bindings): void
    {
        if (!$meta->isCompositePk() && $meta->idColumn->idStrategy === 'identity') {
            $generatedId = $this->connection->lastInsertId($meta->idColumn->sequenceName);
            $idValue     = ($generatedId !== '' && ctype_digit($generatedId))
                ? (int) $generatedId
                : $generatedId;

            $idRef  = new \ReflectionClass($entity);
            $idRef->getProperty($meta->idColumn->propertyName)->setValue($entity, $idValue);

            $insertedRow = [$meta->idColumn->columnName => $idValue];
        } else {
            $pkNames     = array_map(static fn(ColumnMetadata $col): string => $col->columnName, $meta->allIdColumns());
            $insertedRow = array_combine(
                $pkNames,
                array_map(static fn(string $name): mixed => $bindings[$name] ?? null, $pkNames),
            );
        }

        $this->storeIdentity(meta: $meta, identity: $meta->extractIdentity($insertedRow), entity: $entity);
    }

    /** Keeps an entity in the IdentityMap under its identity, once it has one. */
    private function storeIdentity(ClassMetadata $meta, mixed $identity, Entity $entity): void
    {
        if ($identity !== null) {
            $this->identityMap->store(class: $meta->identityClass(), id: $identity, entity: $entity);
        }
    }

    /**
     * WHERE terms matching every primary-key column of a row, single or
     * composite, and their bindings named "{$prefix}{column}".
     *
     * @param array<string, mixed> $row
     * @return array{list<string>, array<string, mixed>} the terms (joined with AND by the caller) and the bindings
     */
    private function pkWhere(ClassMetadata $meta, array $row, string $prefix): array
    {
        $columns = array_map(static fn(ColumnMetadata $col): string => $col->columnName, $meta->allIdColumns());
        if ($meta->rlsEnabled) {
            if (($row['tenant_id'] ?? null) !== $this->identityMap->requireTenant()) {
                throw TenantBoundaryException::entityOfAnotherTenant();
            }
            if (!in_array(needle: 'tenant_id', haystack: $columns, strict: true)) {
                $columns[] = 'tenant_id';
            }
        }
        $params  = array_map(static fn(string $col): string => $prefix . $col, $columns);

        return [
            array_map(static fn(string $col): string => "{$col} = :{$prefix}{$col}", $columns),
            array_combine($params, array_map(static fn(string $col): mixed => $row[$col], $columns)),
        ];
    }

    /** A new row has version 0, and so has its entity: one that was removed before still held the version of the old row. */
    private static function startVersion(Entity $entity, ClassMetadata $meta): void
    {
        $property = new \ReflectionProperty($entity, (string) $meta->versionProperty);
        if ($property->isInitialized($entity) && self::versionValue($property->getValue($entity)) !== 0) {
            $property->setValue($entity, 0);
        }
    }

    /** The in-memory row version: a version left null (never set before the INSERT stored 0) counts as 0. */
    private static function versionValue(mixed $raw): int
    {
        return $raw === null ? 0 : (int) ScalarValue::scalar($raw, 'version');
    }

    private function executeUpdate(Entity $entity, ChangeSet $changeSet): void
    {
        $meta    = $this->metadata->get($entity::class);
        $changes = $changeSet->currentValues();
        if ($meta->versionColumn !== null) {
            unset($changes[$meta->versionColumn]);
        }
        $columns = array_keys($changes);
        $sets    = array_map(static fn(string $col): string => "{$col} = :__set_{$col}", $columns);
        $idRow   = $this->hydrator->extract($meta, $entity);

        // WHERE clause supporting both single and composite PKs
        [$whereParts, $whereBindings] = $this->pkWhere(meta: $meta, row: $idRow, prefix: '__where_');
        $bindings = [
            ...array_combine(
                array_map(static fn(string $col): string => "__set_{$col}", $columns),
                $changes,
            ),
            ...$whereBindings,
        ];

        // Optimistic locking — append WHERE version = :expected
        $versionProp    = null;
        $currentVersion = 0;
        if ($meta->versionColumn !== null && $meta->versionProperty !== null) {
            $versionProp     = (new \ReflectionClass($entity))->getProperty($meta->versionProperty);
            $currentVersion  = $this->expectedVersion($entity, $meta);
            $bindings['__version_expected'] = $currentVersion;
            $whereParts[]    = "{$meta->versionColumn} = :__version_expected";

            // Increment version in SET
            $sets[]          = "{$meta->versionColumn} = {$meta->versionColumn} + 1";
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            $meta->qualifiedTable(),
            implode(', ', $sets),
            implode(' AND ', $whereParts),
        );

        $affectedRows = $this->connection->execute($sql, $bindings);

        // If optimistic locking and 0 rows affected → concurrent modification
        if ($versionProp !== null && $affectedRows === 0) {
            throw OptimisticLockException::versionMismatch(
                entityClass: $meta->class,
                id: $meta->extractIdentity($idRow),
                expectedVersion: $currentVersion,
            );
        }

        if ($meta->rlsEnabled && $affectedRows !== 1) {
            throw TenantBoundaryException::scopedWriteMissed();
        }

        // Bump the in-memory version, and that of the snapshot, which a restore in the same flush expects
        if ($versionProp !== null) {
            $versionProp->setValue($entity, $currentVersion + 1);
            $this->snapshotVersion(entity: $entity, meta: $meta, version: $currentVersion + 1);
        }

        $this->writeAuditRow(meta: $meta, changeSet: $changeSet, entityIdentity: $meta->extractIdentity($idRow));
    }

    /** Audit log — writes the change row inside the flush TX (SPEC-001 §3.3). */
    private function writeAuditRow(ClassMetadata $meta, ChangeSet $changeSet, mixed $entityIdentity): void
    {
        if ($meta->auditable === null) {
            return;
        }

        $auditResult = (new \KaririCode\ORM\Core\Behavior\AuditableBehavior($this->clock))->buildAuditInsert(
            attribute: $meta->auditable,
            meta: $meta,
            entityId: $entityIdentity,
            changeMap: $changeSet->all(),
            actorId: $this->behaviors->currentActorId(),
        );
        if ($auditResult !== null) {
            $this->connection->execute($auditResult['sql'], $auditResult['bindings']);
        }
    }

    /**
     * Handles regular remove() — respects #[SoftDeletable].
     * Hard-delete goes through executeDelete().
     */
    private function executeRemove(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);

        if ($meta->softDeleteColumn !== null) {
            $this->executeSoftDelete(entity: $entity, meta: $meta, softCol: $meta->softDeleteColumn);
        } else {
            $this->executeDelete($entity);
        }
    }

    /**
     * Issues UPDATE SET softDeleteColumn = NULL inside the flush transaction.
     * Stamps the entity in-memory so callers see it as restored immediately.
     */
    private function executeRestore(Entity $entity): void
    {
        $meta    = $this->metadata->get($entity::class);
        $softCol = $meta->softDeleteColumn ?? throw EntityNotSoftDeletableException::on($meta->class);

        $this->removeOrRestore(entity: $entity, prefix: 'rst_', set: "{$softCol} = NULL", extra: []);

        // Clear the in-memory deleted_at so callers see the entity as restored
        self::stampDeletion(entity: $entity, meta: $meta, softCol: $softCol, deletedAt: null);
        $this->cascade()->ids->back($entity);
    }

    /** The moment of the deletion into the property of its column, when there is one; null for none. */
    private static function stampDeletion(Entity $entity, ClassMetadata $meta, string $softCol, ?\DateTimeImmutable $deletedAt): void
    {
        $property = $meta->propertyForColumn($softCol);
        $ref      = new \ReflectionClass($entity);
        if ($property !== null && $ref->hasProperty($property)) {
            $ref->getProperty($property)->setValue($entity, $deletedAt);
        }
    }

    private function executeSoftDelete(Entity $entity, ClassMetadata $meta, string $softCol): void
    {
        // Compute the deletion timestamp in PHP and bind it as a parameter.
        // Using a bound value instead of the SQL NOW() function keeps soft-delete
        // portable across PostgreSQL, MySQL, and SQLite (which has no NOW()), and
        // guarantees the in-memory stamp matches the persisted value exactly.
        $deletedAt    = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $deletedAtStr = $deletedAt->format('Y-m-d H:i:s.u');

        if (!$this->hasNoRow($entity)) {
            $this->removeOrRestore(entity: $entity, prefix: 'soft_', set: "{$softCol} = :soft_ts", extra: ['soft_ts' => $deletedAtStr]);
        }

        // Stamp the entity in-memory with the SAME instant persisted above
        self::stampDeletion(entity: $entity, meta: $meta, softCol: $softCol, deletedAt: $deletedAt);
        $this->snapshotSoftDelete(entity: $entity, meta: $meta, softCol: $softCol);

        // Cascade soft-delete to the related entities that are still its own (ADR-010).
        // A lazy collection is read; an array or has_one that nobody loaded holds none.
        foreach ($meta->softDeleteCascade as $relationProperty) {
            $refClass = new \ReflectionClass($entity);
            if (!$refClass->hasProperty($relationProperty)) {
                continue;
            }
            $held = self::loadedEntities($refClass->getProperty($relationProperty)->getValue($entity));
            foreach ($this->cascade()->own(holder: $entity, property: $relationProperty, held: $held, rowOf: $this->rowOf(...)) as $child) {
                $childMeta = $this->metadata->get($child::class);
                // One removed on its own account is written once, as its own removal, and one that is marked keeps its moment
                if ($childMeta->softDeleteColumn !== null && $this->stateOf($child) !== EntityState::Removed && !$this->isMarkedAlready($child)) {
                    $this->discardNew($child);
                    $this->softDeletedWith[spl_object_id($child)] = $child;
                    $this->executeSoftDelete(entity: $child, meta: $childMeta, softCol: $childMeta->softDeleteColumn);
                }
            }
        }
    }

    /**
     * Whether the row of the entity has the mark of a soft delete, and keeps it: no restore() is pending, and the
     * application has not taken it off by hand.
     */
    private function isMarkedAlready(Entity $entity): bool
    {
        $oid  = spl_object_id($entity);
        $meta = $this->metadata->get($entity::class);
        if ($meta->softDeleteColumn === null || isset($this->restoreEntities[$oid])) {
            return false;
        }

        return $this->cascade()->ids->markedRow($entity) !== null
            || isset($this->snapshots[$oid][$meta->softDeleteColumn], $this->hydrator->extract($meta, $entity)[$meta->softDeleteColumn]);
    }

    /** @return array<string, mixed>|null the row of an entity, as last read or written; null when it is not known */
    private function rowOf(Entity $entity): ?array
    {
        $row = $this->snapshots[spl_object_id($entity)] ?? $this->cascade()->ids->markedRow($entity);

        return $row === [] ? null : $row;
    }

    /** The deletion written here is no change for a later flush: a child that the cascade reached stays managed, and the entity may be again. */
    private function snapshotSoftDelete(Entity $entity, ClassMetadata $meta, string $softCol): void
    {
        $oid = spl_object_id($entity);
        if (($this->snapshots[$oid] ?? []) !== []) {
            $this->snapshots[$oid][$softCol] = $this->hydrator->extract($meta, $entity)[$softCol] ?? null;
        }
    }

    private function expectedVersion(Entity $entity, ClassMetadata $meta): int
    {
        $property = new \ReflectionProperty($entity, (string) $meta->versionProperty);
        $actual = self::versionValue($property->getValue($entity));
        $snapshot = $this->snapshots[spl_object_id($entity)] ?? [];
        $expected = self::versionValue($snapshot[(string) $meta->versionColumn] ?? $actual);
        if ($actual !== $expected) {
            throw OptimisticLockException::versionMismatch(entityClass: $meta->class, id: $meta->extractIdentity($snapshot), expectedVersion: $expected);
        }

        return $expected;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function removeOrRestore(Entity $entity, string $prefix, ?string $set, array $extra): void
    {
        $meta = $this->metadata->get($entity::class);
        $row = $this->hydrator->extract($meta, $entity);
        [$where, $bindings] = $this->pkWhere(meta: $meta, row: $row, prefix: $prefix);
        $column = $meta->versionColumn;
        $version = null;
        if ($column !== null) {
            $version = $this->expectedVersion($entity, $meta);
            $where[] = "{$column} = :__version_expected";
            $bindings['__version_expected'] = $version;
            if ($set !== null) {
                $set .= ", {$column} = {$column} + 1";
            }
        }

        $table = $meta->qualifiedTable();
        $sql = $set === null ? "DELETE FROM {$table}" : "UPDATE {$table} SET {$set}";
        $affected = $this->connection->execute($sql . ' WHERE ' . implode(' AND ', $where), [...$extra, ...$bindings]);
        if ($version !== null && $affected !== 1) {
            throw OptimisticLockException::versionMismatch(entityClass: $meta->class, id: $meta->extractIdentity($row), expectedVersion: $version);
        }
        if ($meta->rlsEnabled && $affected !== 1) {
            throw TenantBoundaryException::scopedWriteMissed();
        }
        if ($version !== null && $set !== null) {
            (new \ReflectionProperty($entity, (string) $meta->versionProperty))->setValue($entity, $version + 1);
            $this->snapshotVersion(entity: $entity, meta: $meta, version: $version + 1);
        }
    }

    /**
     * Whether a removed entity has no row to lose: it never got one, or an earlier flush deleted it. The row that has
     * its id by now, if any, is another's.
     */
    private function hasNoRow(Entity $entity): bool
    {
        return $this->cascade()->ids->hasNoRow($entity);
    }

    /** Whether an entity has no row, as hasNoRow() says, and waits for none either. */
    private function isGone(Entity $entity): bool
    {
        return $this->cascade()->ids->isGone($entity);
    }

    /**
     * The row has this version now: another write of the same flush, or of a
     * later one, expects it, and a version of our own is no conflict.
     */
    private function snapshotVersion(Entity $entity, ClassMetadata $meta, int $version): void
    {
        $oid = spl_object_id($entity);
        if (isset($this->snapshots[$oid][(string) $meta->versionColumn])) {
            $this->snapshots[$oid][(string) $meta->versionColumn] = $version;
        }
    }

    private function executeDelete(Entity $entity): void
    {
        if ($this->hasNoRow($entity)) {
            return;
        }
        $meta  = $this->metadata->get($entity::class);
        $row   = $this->hydrator->extract($meta, $entity);

        $this->removeOrRestore(entity: $entity, prefix: 'del_', set: null, extra: []);

        $this->identityMap->remove($meta->identityClass(), $meta->extractIdentity($row));
    }

    /**
     * The entities a loaded relation property holds: one for hasOne, each
     * element for hasMany; nothing for null or a value that is no entity.
     *
     * @return list<Entity>
     */
    private static function loadedEntities(mixed $related): array
    {
        $candidates = is_iterable($related) ? iterator_to_array($related, false) : [$related];

        return array_values(array_filter($candidates, static fn(mixed $child): bool => $child instanceof Entity));
    }

    private function cascade(): RelationCascade
    {
        return $this->cascade ??= new RelationCascade(metadata: $this->metadata, hydrator: $this->hydrator, identityMap: $this->identityMap);
    }

    /**
     * Cascades a removal to the related entities first, so they are deleted
     * before the entity whose key they hold; an entity already on the way
     * out is skipped. One that is gone took along what it had: it reaches no
     * other, and no other reaches it.
     *
     * @param \Closure(Entity): void $remove
     * @param \Closure(Entity): bool $spares whether the removal leaves a related entity as it is
     */
    private function removeCascading(Entity $entity, \Closure $remove, \Closure $spares): void
    {
        $oid = spl_object_id($entity);
        if (isset($this->removing[$oid]) || $this->isGone($entity)) {
            return;
        }

        $this->removing[$oid] = true;
        try {
            $this->cascade()->removeFrom(entity: $entity, remove: function (Entity $related) use ($remove, $spares, $oid): void {
                $child = spl_object_id($related);
                if (isset($this->removedWith[$child])) {
                    $this->removedWith[$child][$oid] = true;
                } elseif ($this->stateOf($related) !== EntityState::Removed && !isset($this->removing[$child]) && !$this->isGone($related) && !$spares($related)) {
                    $remove($related);
                    $this->removedWith[$child] = [$oid => true];
                }
            }, rowOf: $this->rowOf(...));
        } finally {
            unset($this->removing[$oid]);
        }
    }

    /**
     * Keeps what takeBackRemoval() needs to know, and that an entity which was to be inserted has no row to delete. A
     * removal asked for by name no longer belongs to a cascade; a cascade notes itself after this.
     */
    private function markRemoved(Entity $entity): int
    {
        $this->manageMarked($entity);
        $oid = spl_object_id($entity);
        if (isset($this->newEntities[$oid])) {
            $this->removedNew[$oid] = true;
            $this->cascade()->ids->discard($entity);
        } else {
            $this->discardNew($entity);
        }
        unset($this->removedWith[$oid]);

        return $oid;
    }

    /**
     * Notes that there is no row to delete or to mark when $entity is new, as one that nobody persisted and that only a
     * removed one holds. One with an id may stand for a row that was not read.
     */
    private function discardNew(Entity $entity): void
    {
        if ($this->stateOf($entity) !== EntityState::Managed && !$this->canBeRow($entity)) {
            $this->cascade()->ids->discard($entity);
        }
    }

    /**
     * An entity that a flush left without a row is about to get another. That one is not deleted: the mark was for the
     * old one. What a new entity holds there is what it is inserted with.
     */
    private function unmark(Entity $entity, ClassMetadata $meta): void
    {
        $oid = spl_object_id($entity);
        if ($meta->softDeleteColumn !== null && $this->hasNoRow($entity) && !isset($this->newEntities[$oid]) && !isset($this->removedNew[$oid])) {
            self::stampDeletion(entity: $entity, meta: $meta, softCol: $meta->softDeleteColumn, deletedAt: null);
        }
    }

    /**
     * An entity that a flushed soft delete marked has its row still. It is managed again, with that row: its changes
     * are an UPDATE, no second row is inserted, and the mark stays until restore().
     */
    private function manageMarked(Entity $entity): void
    {
        $ids = $this->cascade()->ids;
        $row = $ids->markedRow($entity);
        if ($row === null) {
            return;
        }
        $ids->back($entity);
        $oid = spl_object_id($entity);
        $this->managedEntities[$oid] = $entity;
        $this->snapshots[$oid]       = $row;

        // find() may have dropped it since, as it does with a deleted one
        $meta = $this->metadata->get($entity::class);
        /** @var mixed $identity */
        $identity = $meta->extractIdentity($this->hydrator->extract($meta, $entity));
        if (!$this->identityMap->has($meta->identityClass(), $identity)) {
            $this->storeIdentity(meta: $meta, identity: $identity, entity: $entity);
        }
    }

    /**
     * Cancels a removal that is not flushed yet, because the last call on an
     * entity decides, and with it the removals that it alone cascaded to. An
     * entity with a row is managed again, a new one is new again, and one that
     * an earlier flush deleted is neither.
     */
    private function takeBackRemoval(Entity $entity): void
    {
        $oid = spl_object_id($entity);
        if (!isset($this->removedEntities[$oid]) && !isset($this->forceDeleteEntities[$oid])) {
            return;
        }

        if (isset($this->removedNew[$oid])) {
            $this->newEntities[$oid] = $entity;
            $this->cascade()->ids->schedule($entity);
        } elseif (!$this->hasNoRow($entity)) {
            $this->managedEntities[$oid] = $entity;
        }
        unset($this->removedEntities[$oid], $this->forceDeleteEntities[$oid], $this->removedNew[$oid], $this->removedWith[$oid]);

        foreach (array_keys(array_filter($this->removedWith, static fn(array $causes): bool => isset($causes[$oid]))) as $child) {
            unset($this->removedWith[$child][$oid]);
            $related = $this->removedEntities[$child] ?? $this->forceDeleteEntities[$child] ?? null;
            if ($related !== null && $this->removedWith[$child] === []) {
                $this->takeBackRemoval($related);
            }
        }
    }

    /** Whether an entity that is not tracked can stand for a row: its id is set, and no flush deleted the row. */
    private function canBeRow(Entity $entity): bool
    {
        return !$this->hasNoRow($entity)
            && ($this->metadata->get($entity::class)->isCompositePk() || $this->cascade()->ids->idOf($entity) !== null);
    }

    /**
     * Persists an entity that a relation reached and that the session does not know. A new one is inserted. One that
     * another session read has a row, so it gives its id to the belongs_to that holds it and is that session's still;
     * only when a has_one or has_many holds it is it managed here too, because the key of the parent goes to its row.
     */
    private function persistHeld(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if (!$this->isOfAnotherSession($entity, $meta)) {
            $this->scheduleInsert($entity);

            return;
        }

        $row = $this->hydrator->extract($meta, $entity);
        /** @var mixed $id */
        $id = $meta->extractIdentity($row);
        $this->trackGhost($entity, $id);
        if ($this->cascade()->keys->parentsOf($entity) === []) {
            return;
        }
        $this->trackManaged($entity, $row);
        $this->cascade()->keys->trackReferences($entity);
        if (!$this->identityMap->has($meta->identityClass(), $id)) {
            $this->storeIdentity(meta: $meta, identity: $id, entity: $entity);
        }
    }

    /**
     * Whether the entity stands for a row that another session read. An id that the database generates says so when a
     * row has it: the application may have set it, or a flush that was rolled back. One that the application gives says
     * nothing, and the INSERT decides (ADR-018).
     */
    private function isOfAnotherSession(Entity $entity, ClassMetadata $meta): bool
    {
        $ids = $this->cascade()->ids;
        if ($ids->isReference($entity)) {
            return true;
        }

        return !$meta->isCompositePk()
            && $meta->idColumn->idStrategy === 'identity'
            && $ids->markedRow($entity) === null
            && $this->canBeRow($entity)
            && $this->hasRowInDatabase($entity, $meta);
    }

    /** In a transaction, without which PostgreSQL shows no row of a tenant. */
    private function hasRowInDatabase(Entity $entity, ClassMetadata $meta): bool
    {
        if ($meta->rlsEnabled) {
            $this->connection->setTenantId($this->identityMap->requireTenant());
        }
        [$where, $bindings] = $this->pkWhere(meta: $meta, row: $this->hydrator->extract($meta, $entity), prefix: 'held_');
        $this->connection->beginTransaction();
        try {
            $row = $this->connection->fetchOne("SELECT {$meta->idColumn->columnName} FROM {$meta->qualifiedTable()} WHERE " . implode(' AND ', $where), $bindings);
            $this->connection->commit();

            return $row !== null;
        } catch (\Throwable $failure) {
            TransactionRollback::afterFailure($this->connection, $failure);
            throw $failure;
        }
    }

    /**
     * Neither tracked nor the IdentityMap's instance of its id, nor a reference
     * of another session, unless a parent here has a key for it: an entity that
     * a cascaded persist must insert, or manage, also again when a soft delete
     * marked it. A ghost is read here.
     */
    private function isUnknown(Entity $entity): bool
    {
        if ($this->stateOf($entity) !== EntityState::Detached) {
            return false;
        }
        if ($this->cascade()->ids->markedRow($entity) !== null) {
            return true;
        }

        $meta = $this->metadata->get($entity::class);
        if ($meta->isCompositePk()) {
            return true;
        }

        $id = new \ReflectionProperty($entity, $meta->idColumn->propertyName);

        return !$id->isInitialized($entity)
            || $id->getValue($entity) === null
            || ($this->identityMap->get($meta->identityClass(), $id->getValue($entity)) !== $entity
                && (!$this->cascade()->ids->isReference($entity) || $this->cascade()->keys->parentsOf($entity) !== []));
    }

    /**
     * The cached rows that the flush made stale: those of the cacheable
     * entities it changed or removed, also by the cascade of a soft delete; an
     * insert leaves the cache alone (the first find() fills it). The ids are
     * read before the commit: until the outermost one, an entity that is
     * persisted again may get another id.
     *
     * @param FlushWork $work
     * @return list<array{class-string, mixed}>
     */
    private function staleRows(array $work): array
    {
        $stale = [];
        foreach ([...$work['updates'], ...$work['deletes'], ...$work['restores'], ...$work['forceDeletes'], ...$this->softDeletedWith] as $entity) {
            $meta = $this->metadata->get($entity::class);
            if ($meta->isCacheable()) {
                $stale[] = [$meta->identityClass(), $meta->extractIdentity($this->hydrator->extract($meta, $entity))];
            }
        }

        return $stale;
    }

    /** @param array<int, Entity> $entities */
    private function fireCallbacksFor(array $entities, string $event): void
    {
        foreach ($entities as $entity) {
            $this->fireCallbacks($entity, $event);
        }
    }

    /** The callbacks are public methods AttributeReader found by their lifecycle attribute. */
    private function fireCallbacks(Entity $entity, string $event): void
    {
        $meta = $this->metadata->get($entity::class);
        foreach ($meta->callbacksFor($event) as $method) {
            (new \ReflectionMethod($entity, $method))->invoke($entity);
        }
    }

    /** @return list<\KaririCode\ORM\Contract\DomainEvent> */
    private function drainEvents(Entity $entity): array
    {
        if ($entity instanceof TransactionalAggregateRoot) {
            return $this->stageTransactionalEvents($entity);
        }
        if ($entity instanceof AggregateRoot) {
            return $entity->drainDomainEvents();
        }
        return [];
    }

    private function eventIsStaged(DomainEvent $event): bool
    {
        return $this->connection instanceof KeyedCommitCallbacks
            && $this->connection->inTransaction()
            && $this->connection->hasCommitKey(OutboxEnvelope::stagingKey($event));
    }

    /** @return list<DomainEvent> */
    private function stageTransactionalEvents(TransactionalAggregateRoot $entity): array
    {
        $events = [];
        foreach ($entity->pendingDomainEvents() as $event) {
            $id = $event->eventId;
            $acknowledge = static function () use ($entity, $id): void {
                $entity->acknowledgeDomainEvents([$id]);
            };
            if ($this->connection instanceof KeyedCommitCallbacks) {
                if (!$this->connection->afterCommitOnce(OutboxEnvelope::stagingKey($event), $acknowledge)) {
                    continue;
                }
            } else {
                $this->connection->afterCommit($acknowledge);
            }
            $events[] = $event;
        }

        return $events;
    }
}

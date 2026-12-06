<?php

declare(strict_types=1);

namespace KaririCode\ORM\UnitOfWork;

use KaririCode\ORM\Behavior\BehaviorRegistry;
use KaririCode\ORM\Contract\AggregateRoot;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\UnitOfWork as UnitOfWorkContract;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Exception\ReadOnlyException;
use KaririCode\ORM\Exception\SoftDeleteException;
use KaririCode\ORM\Flush\FlushListenerRegistry;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\ColumnMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Outbox\OutboxWriter;

// ── UnitOfWork ───────────────────────────────────────────────────────

/**
 * Accumulates entity state changes and persists them in a single atomic
 * transaction on flush() (Fowler PoEAA §184).
 *
 * Flush execution order (ADR-ORM-003 §5, V4.1 update):
 *   1. BehaviorRegistry::runPrePersist (Timestampable, Blameable, …)
 *   2. BehaviorRegistry::runPreUpdate
 *   3. Entity lifecycle callbacks: prePersist, preUpdate, preRemove
 *   4. INSERT new entities
 *   5. UPDATE dirty entities (minimal — only changed columns via ChangeSet)
 *      → with optimistic locking: WHERE version = :v; throws on 0 rows affected
 *   6. DELETE removed entities
 *      → soft-delete: UPDATE SET deleted_at = :ts (bound, portable) when #[SoftDeletable]
 *   7. Write outbox entries for all domain events drained from aggregates
 *   8. COMMIT
 *   9. postPersist / postUpdate / postRemove (outside TX — non-fatal)
 *  10. reset() — always via finally
 *
 * Thread safety: one UoW per request. Never share across request boundaries
 * in Swoole workers.
 *
 * @phpstan-type FlushWork array{inserts: array<int, Entity>, updates: array<int, Entity>, deletes: array<int, Entity>, restores: array<int, Entity>, forceDeletes: array<int, Entity>}
 * @phpstan-type FlushChanges array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>}
 * @psalm-type FlushWork = array{inserts: array<int, Entity>, updates: array<int, Entity>, deletes: array<int, Entity>, restores: array<int, Entity>, forceDeletes: array<int, Entity>}
 * @psalm-type FlushChanges = array{inserts: list<Entity>, updates: list<Entity>, deletes: list<Entity>, restores: list<Entity>, forceDeletes: list<Entity>}
 */
final class UnitOfWork implements UnitOfWorkContract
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
        $oid = spl_object_id($entity);
        $this->newEntities[$oid] = $entity;
        unset($this->removedEntities[$oid], $this->forceDeleteEntities[$oid], $this->restoreEntities[$oid]);
    }

    #[\Override]
    public function scheduleUpdate(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        $oid = spl_object_id($entity);
        if (!isset($this->newEntities[$oid])) {
            $this->managedEntities[$oid] = $entity;
        }
    }

    #[\Override]
    public function scheduleDelete(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if ($meta->readOnly) {
            throw ReadOnlyException::mutationNotAllowed($entity::class);
        }
        $oid = spl_object_id($entity);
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
        $oid = spl_object_id($entity);
        $this->forceDeleteEntities[$oid] = $entity;
        unset($this->newEntities[$oid], $this->managedEntities[$oid], $this->removedEntities[$oid], $this->restoreEntities[$oid]);
    }

    /**
     * Schedules UPDATE SET softDeleteColumn = NULL for a soft-deleted entity.
     * Used by Session::restore(). Runs inside the flush transaction —
     * atomic with all other pending changes (ADR-ORM-010 §4).
     *
     * @throws \KaririCode\ORM\Exception\SoftDeleteException if entity is not soft-deletable
     */
    #[\Override]
    public function scheduleRestore(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if (!$meta->isSoftDeletable()) {
            throw SoftDeleteException::entityNotSoftDeletable($entity::class);
        }
        $oid = spl_object_id($entity);
        $this->restoreEntities[$oid] = $entity;
        unset($this->removedEntities[$oid], $this->forceDeleteEntities[$oid]);
    }

    /** @param array<string, mixed> $snapshot */
    #[\Override]
    public function trackManaged(Entity $entity, array $snapshot): void
    {
        $oid = spl_object_id($entity);
        $this->managedEntities[$oid] = $entity;
        $this->snapshots[$oid]       = $snapshot;
    }

    // ── Flush ────────────────────────────────────────────────────────────

    #[\Override]
    public function flush(): void
    {
        $work = $this->pendingWork();

        // Fast-path: nothing to write → no transaction, and tracking is kept intact.
        if ($work === null) {
            return;
        }

        $changes   = self::changesOf($work);
        $committed = false;

        try {
            // 1–2: Behaviors (Timestampable, Blameable, …) — outside TX, dirty-only
            $this->runBehaviors($work);

            // preFlush observers — after behavior hooks, before TX (ADR-ORM-023)
            $this->flushListeners->firePreFlush($changes);

            $this->writeInTransaction($work);
            $committed = true;
        } finally {
            if ($committed) {
                $this->commitState($work);
            } else {
                $this->discardFailedFlush();
            }
        }

        // 9: post-hooks — outside TX; failures here do not roll back
        $this->fireCallbacksFor($work['inserts'], 'postPersist');
        $this->fireCallbacksFor($work['updates'], 'postUpdate');
        $this->fireCallbacksFor($work['deletes'], 'postRemove');

        // postFlush observers — after lifecycle callbacks; exceptions rethrown after all fire
        $this->flushListeners->firePostFlush($changes);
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
     * @return FlushWork|null
     */
    private function pendingWork(): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }

        $work = [
            'inserts'      => $this->newEntities,
            'updates'      => $this->collectDirtyEntities(),
            'deletes'      => $this->removedEntities,
            'restores'     => $this->restoreEntities,
            'forceDeletes' => $this->forceDeleteEntities,
        ];

        return array_filter($work) === [] ? null : $work;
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
     */
    private function writeInTransaction(array $work): void
    {
        $this->connection->beginTransaction();

        try {
            // 3: Entity lifecycle callbacks
            $this->fireCallbacksFor($work['inserts'], 'prePersist');
            $this->fireCallbacksFor($work['updates'], 'preUpdate');
            $this->fireCallbacksFor($work['deletes'], 'preRemove');

            // 4–6: the writes; 7: outbox — same transaction as the entity changes
            $events = $this->executeWrites($work);
            if ($events !== []) {
                $this->outbox->writeAll($this->connection, $events);
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    /**
     * INSERTs, UPDATEs (change set recomputed after behaviors and callbacks),
     * DELETEs and soft-deletes, force-deletes and restores, in that order.
     *
     * @param FlushWork $work
     * @return list<\KaririCode\ORM\Contract\DomainEvent> the events the written entities recorded
     */
    private function executeWrites(array $work): array
    {
        $events = [];

        foreach ($work['inserts'] as $entity) {
            $this->executeInsert($entity);
            array_push($events, ...$this->drainEvents($entity));
        }

        foreach ($work['updates'] as $oid => $entity) {
            $changeSet = $this->comparer->compare(
                $this->metadata->get($entity::class),
                $entity,
                $this->snapshots[$oid] ?? [],
            );
            if (!$changeSet->isEmpty()) {
                $this->executeUpdate($entity, $changeSet);
                array_push($events, ...$this->drainEvents($entity));
            }
        }

        foreach ($work['deletes'] as $entity) {
            $this->executeRemove($entity);
            array_push($events, ...$this->drainEvents($entity));
        }

        // Force-deletes bypass soft-delete
        foreach ($work['forceDeletes'] as $entity) {
            $this->executeDelete($entity);
            array_push($events, ...$this->drainEvents($entity));
        }

        // Restores: UPDATE SET softDeleteColumn = NULL
        foreach ($work['restores'] as $entity) {
            $this->executeRestore($entity);
        }

        return $events;
    }

    /**
     * Managed entities whose persisted columns differ from their snapshot.
     *
     * @return array<int, Entity> keyed by spl_object_id
     */
    private function collectDirtyEntities(): array
    {
        $dirty = [];
        foreach ($this->managedEntities as $oid => $entity) {
            $changeSet = $this->comparer->compare(
                $this->metadata->get($entity::class),
                $entity,
                $this->snapshots[$oid] ?? [],
            );
            if (!$changeSet->isEmpty()) {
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
        foreach ($work['deletes'] + $work['forceDeletes'] as $oid => $_) {
            unset($this->managedEntities[$oid], $this->snapshots[$oid]);
        }

        foreach ($work['inserts'] + $work['updates'] + $work['restores'] as $oid => $entity) {
            $this->managedEntities[$oid] = $entity;
            $this->snapshots[$oid]       = $this->hydrator->extract($this->metadata->get($entity::class), $entity);
        }

        $this->newEntities         = array_diff_key($this->newEntities, $work['inserts']);
        $this->removedEntities     = array_diff_key($this->removedEntities, $work['deletes']);
        $this->forceDeleteEntities = array_diff_key($this->forceDeleteEntities, $work['forceDeletes']);
        $this->restoreEntities     = array_diff_key($this->restoreEntities, $work['restores']);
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
        $changeSet = $this->comparer->compare($meta, $entity, $this->snapshots[$oid] ?? []);

        return !$changeSet->isEmpty();
    }

    #[\Override]
    public function pendingChanges(): array
    {
        $updates = [];
        foreach ($this->managedEntities as $oid => $entity) {
            $meta      = $this->metadata->get($entity::class);
            $changeSet = $this->comparer->compare($meta, $entity, $this->snapshots[$oid] ?? []);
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

    private function executeInsert(Entity $entity): void
    {
        $meta  = $this->metadata->get($entity::class);
        $row   = $this->hydrator->extract($meta, $entity);
        $cols  = $meta->insertableColumns();

        if ($cols === []) {
            return;
        }

        $colNames = array_map(static fn(ColumnMetadata $c): string => $c->columnName, $cols);
        $params   = array_map(static fn(ColumnMetadata $c): string => ':' . $c->columnName, $cols);
        $bindings = array_combine(
            $colNames,
            array_map(static fn(string $name): mixed => $row[$name] ?? null, $colNames),
        );

        // Include version = 0 on INSERT when optimistic locking is enabled
        if ($meta->hasOptimisticLock() && $meta->versionColumn !== null
            && !in_array($meta->versionColumn, $colNames, true)
        ) {
            $colNames[] = $meta->versionColumn;
            $params[]   = ':__version_init';
            $bindings['__version_init'] = 0;
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $meta->qualifiedTable(),
            implode(', ', $colNames),
            implode(', ', $params),
        );

        $this->connection->execute($sql, $bindings);

        $this->storeInsertedIdentity($meta, $entity, $bindings);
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
        if (!$meta->isCompositePk()
            && $meta->idColumn->idStrategy === 'identity'
            && $meta->idColumn->generated
        ) {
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

        $this->storeIdentity($meta, $meta->extractIdentity($insertedRow), $entity);
    }

    /** Keeps an entity in the IdentityMap under its identity, once it has one. */
    private function storeIdentity(ClassMetadata $meta, mixed $identity, Entity $entity): void
    {
        if ($identity !== null) {
            $this->identityMap->store($meta->class, $identity, $entity);
        }
    }

    /**
     * WHERE terms matching every primary-key column of a row, single or
     * composite, and their bindings named "{$prefix}{column}".
     *
     * @param array<string, mixed> $row
     * @return array{list<string>, array<string, mixed>} the terms (joined with AND by the caller) and the bindings
     */
    private static function pkWhere(ClassMetadata $meta, array $row, string $prefix): array
    {
        $columns = array_map(static fn(ColumnMetadata $col): string => $col->columnName, $meta->allIdColumns());
        $params  = array_map(static fn(string $col): string => $prefix . $col, $columns);

        return [
            array_map(static fn(string $col, string $param): string => "{$col} = :{$param}", $columns, $params),
            array_combine($params, array_map(static fn(string $col): mixed => $row[$col], $columns)),
        ];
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
        $columns = array_keys($changes);
        $sets    = array_map(static fn(string $col): string => "{$col} = :__set_{$col}", $columns);
        $idRow   = $this->hydrator->extract($meta, $entity);

        // WHERE clause supporting both single and composite PKs
        [$whereParts, $whereBindings] = self::pkWhere($meta, $idRow, '__where_');
        $bindings = [
            ...array_combine(
                array_map(static fn(string $col): string => "__set_{$col}", $columns),
                array_values($changes),
            ),
            ...$whereBindings,
        ];

        // Optimistic locking — append WHERE version = :expected
        $versionProp    = null;
        $currentVersion = 0;
        if ($meta->hasOptimisticLock() && $meta->versionColumn !== null && $meta->versionProperty !== null) {
            $versionProp     = (new \ReflectionClass($entity))->getProperty($meta->versionProperty);
            $currentVersion  = self::versionValue($versionProp->getValue($entity));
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
                $meta->class,
                $meta->extractIdentity($idRow),
                $currentVersion,
            );
        }

        // Bump the in-memory version so snapshots stay consistent
        if ($versionProp !== null) {
            $versionProp->setValue($entity, $currentVersion + 1);
        }

        $this->writeAuditRow($meta, $changeSet, $meta->extractIdentity($idRow));
    }

    /** Audit log — writes the change row inside the flush TX (ADR-ORM-017). */
    private function writeAuditRow(ClassMetadata $meta, ChangeSet $changeSet, mixed $entityIdentity): void
    {
        if ($meta->auditable === null) {
            return;
        }

        $auditResult = (new \KaririCode\ORM\Behavior\AuditableBehavior())->buildAuditInsert(
            attribute: $meta->auditable,
            meta: $meta,
            entityId: is_scalar($entityIdentity) ? $entityIdentity : json_encode($entityIdentity),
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

        if ($meta->isSoftDeletable()) {
            $this->executeSoftDelete($entity, $meta);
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
        $row     = $this->hydrator->extract($meta, $entity);
        $softCol = $meta->softDeleteColumn ?? throw SoftDeleteException::entityNotSoftDeletable($meta->class);

        [$restoreWhere, $restoreBindings] = self::pkWhere($meta, $row, 'rst_');
        $this->connection->execute(
            sprintf('UPDATE %s SET %s = NULL WHERE %s', $meta->qualifiedTable(), $softCol, implode(' AND ', $restoreWhere)),
            $restoreBindings,
        );

        // Clear the in-memory deleted_at so callers see the entity as restored
        $propName = $meta->propertyForColumn($softCol);
        if ($propName !== null) {
            $ref = new \ReflectionClass($entity);
            if ($ref->hasProperty($propName)) {
                $ref->getProperty($propName)->setValue($entity, null);
            }
        }
    }

    private function executeSoftDelete(Entity $entity, ClassMetadata $meta): void
    {
        $row       = $this->hydrator->extract($meta, $entity);
        $softCol   = $meta->softDeleteColumn ?? throw SoftDeleteException::entityNotSoftDeletable($meta->class);

        // Compute the deletion timestamp in PHP and bind it as a parameter.
        // Using a bound value instead of the SQL NOW() function keeps soft-delete
        // portable across PostgreSQL, MySQL, and SQLite (which has no NOW()), and
        // guarantees the in-memory stamp matches the persisted value exactly.
        $deletedAt    = new \DateTimeImmutable();
        $deletedAtStr = $deletedAt->format('Y-m-d H:i:s.u');

        [$softWhere, $pkBindings] = self::pkWhere($meta, $row, 'soft_');
        $softBindings             = ['soft_ts' => $deletedAtStr, ...$pkBindings];
        $this->connection->execute(
            sprintf('UPDATE %s SET %s = :soft_ts WHERE %s', $meta->qualifiedTable(), $softCol, implode(' AND ', $softWhere)),
            $softBindings,
        );

        // Stamp the entity in-memory with the SAME instant persisted above
        $propName = $meta->propertyForColumn($softCol);
        if ($propName !== null) {
            $ref = new \ReflectionClass($entity);
            if ($ref->hasProperty($propName)) {
                $ref->getProperty($propName)->setValue($entity, $deletedAt);
            }
        }

        // Cascade soft-delete to related entities (ADR-ORM-021 §2).
        // Only cascades to already-loaded relations — does not trigger lazy loads.
        foreach ($meta->softDeleteCascade as $relationProperty) {
            $refClass = new \ReflectionClass($entity);
            if (!$refClass->hasProperty($relationProperty)) {
                continue;
            }
            foreach (self::loadedEntities($refClass->getProperty($relationProperty)->getValue($entity)) as $child) {
                $childMeta = $this->metadata->get($child::class);
                if ($childMeta->isSoftDeletable()) {
                    $this->executeSoftDelete($child, $childMeta);
                }
            }
        }
    }

    private function executeDelete(Entity $entity): void
    {
        $meta  = $this->metadata->get($entity::class);
        $row   = $this->hydrator->extract($meta, $entity);

        [$deleteWhere, $deleteBindings] = self::pkWhere($meta, $row, 'del_');

        $this->connection->execute(
            sprintf('DELETE FROM %s WHERE %s', $meta->qualifiedTable(), implode(' AND ', $deleteWhere)),
            $deleteBindings,
        );

        $this->identityMap->remove($meta->class, $meta->extractIdentity($row));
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
        if ($entity instanceof AggregateRoot) {
            return $entity->drainDomainEvents();
        }
        return [];
    }
}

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
use KaririCode\ORM\Flush\FlushListenerRegistry;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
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
 */
final class UnitOfWork implements UnitOfWorkContract
{
    /** @var array<int, Entity>  spl_object_id => entity */
    private array $newEntities      = [];
    private array $managedEntities  = [];
    private array $removedEntities  = [];
    private array $forceDeleteEntities = [];
    private array $restoreEntities  = [];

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
    public function scheduleRestore(Entity $entity): void
    {
        $meta = $this->metadata->get($entity::class);
        if (!$meta->isSoftDeletable()) {
            throw \KaririCode\ORM\Exception\SoftDeleteException::entityNotSoftDeletable($entity::class);
        }
        $oid = spl_object_id($entity);
        $this->restoreEntities[$oid] = $entity;
        unset($this->removedEntities[$oid], $this->forceDeleteEntities[$oid]);
    }

    /** @param array<string, mixed> $snapshot */
    public function trackManaged(Entity $entity, array $snapshot): void
    {
        $oid = spl_object_id($entity);
        $this->managedEntities[$oid] = $entity;
        $this->snapshots[$oid]       = $snapshot;
    }

    // ── Flush ────────────────────────────────────────────────────────────

    public function flush(): void
    {
        if ($this->isEmpty()) {
            return;
        }

        $newEntities         = $this->newEntities;
        $removedEntities     = $this->removedEntities;
        $forceDeleteEntities = $this->forceDeleteEntities;
        $restoreEntities     = $this->restoreEntities;

        // Dirty set is computed BEFORE behaviors run. Behaviors such as
        // Timestampable stamp updatedAt; running them on every managed entity
        // would make untouched entities dirty (write amplification, wrong audit
        // timestamps, spurious version bumps → OptimisticLockException for
        // concurrent writers). Only entities with real changes are updated.
        $dirtyEntities = $this->collectDirtyEntities();

        // Fast-path: nothing to write → no transaction, and tracking is kept intact.
        if ($newEntities === [] && $dirtyEntities === [] && $removedEntities === []
            && $forceDeleteEntities === [] && $restoreEntities === []
        ) {
            return;
        }

        $allEvents       = [];
        $pendingSnapshot = null;
        $committed       = false;

        try {
            // 1–2: Behaviors (Timestampable, Blameable, …) — outside TX, dirty-only
            foreach ($newEntities as $entity) {
                $this->behaviors->runPrePersist($entity, $this->metadata->get($entity::class));
            }
            foreach ($dirtyEntities as $entity) {
                $this->behaviors->runPreUpdate($entity, $this->metadata->get($entity::class));
            }

            // preFlush observers — after behavior hooks, before TX (ADR-ORM-023)
            $pendingSnapshot = [
                'inserts'      => array_values($newEntities),
                'updates'      => array_values($dirtyEntities),
                'deletes'      => array_values($removedEntities),
                'restores'     => array_values($restoreEntities),
                'forceDeletes' => array_values($forceDeleteEntities),
            ];
            $this->flushListeners->firePreFlush($pendingSnapshot);

            $this->connection->beginTransaction();

            try {
                // 3: Entity lifecycle callbacks
                foreach ($newEntities as $entity) {
                    $this->fireCallbacks($entity, 'prePersist');
                }
                foreach ($dirtyEntities as $entity) {
                    $this->fireCallbacks($entity, 'preUpdate');
                }
                foreach ($removedEntities as $entity) {
                    $this->fireCallbacks($entity, 'preRemove');
                }

                // 4: INSERTs
                foreach ($newEntities as $entity) {
                    $this->executeInsert($entity);
                    array_push($allEvents, ...$this->drainEvents($entity));
                }

                // 5: UPDATEs — change set recomputed after behaviors/callbacks
                foreach ($dirtyEntities as $oid => $entity) {
                    $changeSet = $this->comparer->compare(
                        $this->metadata->get($entity::class),
                        $entity,
                        $this->snapshots[$oid] ?? [],
                    );
                    if (!$changeSet->isEmpty()) {
                        $this->executeUpdate($entity, $changeSet);
                        array_push($allEvents, ...$this->drainEvents($entity));
                    }
                }

                // 6: DELETEs / soft-deletes
                foreach ($removedEntities as $entity) {
                    $this->executeRemove($entity);
                    array_push($allEvents, ...$this->drainEvents($entity));
                }

                // Force-deletes bypass soft-delete
                foreach ($forceDeleteEntities as $entity) {
                    $this->executeDelete($entity);
                    array_push($allEvents, ...$this->drainEvents($entity));
                }

                // Restores: UPDATE SET softDeleteColumn = NULL
                foreach ($restoreEntities as $entity) {
                    $this->executeRestore($entity);
                }

                // 7: Outbox — same transaction as the entity changes
                if ($allEvents !== []) {
                    $this->outbox->writeAll($this->connection, $allEvents);
                }

                $this->connection->commit();
                $committed = true;
            } catch (\Throwable $e) {
                // Guard: a failed COMMIT already ends the transaction server-side; an
                // unconditional rollBack() would throw and mask the original error.
                if ($this->connection->inTransaction()) {
                    $this->connection->rollBack();
                }
                throw $e;
            }
        } finally {
            if ($committed) {
                $this->commitState($newEntities, $dirtyEntities, $removedEntities, $forceDeleteEntities, $restoreEntities);
            } else {
                $this->discardFailedFlush();
            }
        }

        // 9: post-hooks — outside TX; failures here do not roll back
        foreach ($newEntities as $entity) {
            $this->fireCallbacks($entity, 'postPersist');
        }
        foreach ($dirtyEntities as $entity) {
            $this->fireCallbacks($entity, 'postUpdate');
        }
        foreach ($removedEntities as $entity) {
            $this->fireCallbacks($entity, 'postRemove');
        }

        // postFlush observers — after lifecycle callbacks; exceptions rethrown after all fire
        $this->flushListeners->firePostFlush($pendingSnapshot);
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
     * @param array<int, Entity> $inserted
     * @param array<int, Entity> $updated
     * @param array<int, Entity> $removed
     * @param array<int, Entity> $forceDeleted
     * @param array<int, Entity> $restored
     */
    private function commitState(
        array $inserted,
        array $updated,
        array $removed,
        array $forceDeleted,
        array $restored,
    ): void {
        foreach ($removed + $forceDeleted as $oid => $_) {
            unset($this->managedEntities[$oid], $this->snapshots[$oid]);
        }

        foreach ($inserted + $updated + $restored as $oid => $entity) {
            $this->managedEntities[$oid] = $entity;
            $this->snapshots[$oid]       = $this->hydrator->extract($this->metadata->get($entity::class), $entity);
        }

        $this->newEntities         = array_diff_key($this->newEntities, $inserted);
        $this->removedEntities     = array_diff_key($this->removedEntities, $removed);
        $this->forceDeleteEntities = array_diff_key($this->forceDeleteEntities, $forceDeleted);
        $this->restoreEntities     = array_diff_key($this->restoreEntities, $restored);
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

    public function reset(): void
    {
        $this->newEntities          = [];
        $this->managedEntities      = [];
        $this->removedEntities      = [];
        $this->forceDeleteEntities  = [];
        $this->restoreEntities      = [];
        $this->snapshots            = [];
    }

    public function isEmpty(): bool
    {
        return $this->newEntities         === []
            && $this->managedEntities     === []
            && $this->removedEntities     === []
            && $this->forceDeleteEntities === []
            && $this->restoreEntities     === [];
    }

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

        $colNames = array_map(static fn($c) => $c->columnName, $cols);
        $params   = array_map(static fn($c) => ':' . $c->columnName, $cols);
        $bindings = [];

        foreach ($cols as $col) {
            $bindings[$col->columnName] = $row[$col->columnName] ?? null;
        }

        // Include version = 0 on INSERT when optimistic locking is enabled
        if ($meta->hasOptimisticLock() && $meta->versionColumn !== null) {
            if (!in_array($meta->versionColumn, $colNames, true)) {
                $colNames[] = $meta->versionColumn;
                $params[]   = ':__version_init';
                $bindings['__version_init'] = 0;
            }
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $meta->qualifiedTable(),
            implode(', ', $colNames),
            implode(', ', $params),
        );

        $this->connection->execute($sql, $bindings);

        // For DB-generated identity PKs (#[Id(strategy: 'identity')]), the value is
        // assigned by the database, not the application. Read it back via lastInsertId()
        // and stamp the entity — otherwise the entity keeps its default ID and is never
        // registered in the IdentityMap.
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
            $insertedRow = [];
            foreach ($meta->allIdColumns() as $pkCol) {
                $insertedRow[$pkCol->columnName] = $bindings[$pkCol->columnName] ?? null;
            }
        }

        $identity = $meta->extractIdentity($insertedRow);
        if ($identity !== null) {
            $this->identityMap->store($meta->class, $identity, $entity);
        }
    }

    private function executeUpdate(Entity $entity, ChangeSet $changeSet): void
    {
        $meta     = $this->metadata->get($entity::class);
        $changes  = $changeSet->currentValues();
        $sets     = [];
        $bindings = [];

        foreach ($changes as $col => $value) {
            $param             = "__set_{$col}";
            $sets[]            = "{$col} = :{$param}";
            $bindings[$param]  = $value;
        }

        $idRow  = $this->hydrator->extract($meta, $entity);
        // Build WHERE clause supporting both single and composite PKs
        $whereParts = [];
        foreach ($meta->allIdColumns() as $pkCol) {
            $param           = "__where_{$pkCol->columnName}";
            $bindings[$param] = $idRow[$pkCol->columnName];
            $whereParts[]    = "{$pkCol->columnName} = :{$param}";
        }

        // Extract identity once — used for optimistic lock error and audit log
        $entityIdentity = $meta->extractIdentity($idRow);

        // Optimistic locking — append WHERE version = :expected
        $versionProp = null;
        if ($meta->hasOptimisticLock() && $meta->versionColumn !== null && $meta->versionProperty !== null) {
            $versionRef      = new \ReflectionClass($entity);
            $versionProp     = $versionRef->getProperty($meta->versionProperty);
            $currentVersion  = $versionProp->getValue($entity);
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
                $entityIdentity,
                $bindings['__version_expected'],
            );
        }

        // Bump the in-memory version so snapshots stay consistent
        if ($versionProp !== null) {
            $versionProp->setValue($entity, (int) $versionProp->getValue($entity) + 1);
        }

        // Audit log — write change row inside the flush TX (ADR-ORM-017)
        if ($meta->auditable !== null) {
            $auditBehavior = new \KaririCode\ORM\Behavior\AuditableBehavior();
            $actorId       = $this->behaviors->currentActorId();
            $auditResult   = $auditBehavior->buildAuditInsert(
                attribute: $meta->auditable,
                meta: $meta,
                entityId: is_scalar($entityIdentity) ? $entityIdentity : json_encode($entityIdentity),
                changeMap: $changeSet->all(),
                actorId: $actorId,
            );
            if ($auditResult !== null) {
                $this->connection->execute($auditResult['sql'], $auditResult['bindings']);
            }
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
        $softCol = $meta->softDeleteColumn;

        $restoreWhere    = [];
        $restoreBindings = [];
        foreach ($meta->allIdColumns() as $pkCol) {
            $param                    = "rst_{$pkCol->columnName}";
            $restoreBindings[$param]  = $row[$pkCol->columnName];
            $restoreWhere[]           = "{$pkCol->columnName} = :{$param}";
        }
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
        $softCol   = $meta->softDeleteColumn;

        // Compute the deletion timestamp in PHP and bind it as a parameter.
        // Using a bound value instead of the SQL NOW() function keeps soft-delete
        // portable across PostgreSQL, MySQL, and SQLite (which has no NOW()), and
        // guarantees the in-memory stamp matches the persisted value exactly.
        $deletedAt    = new \DateTimeImmutable();
        $deletedAtStr = $deletedAt->format('Y-m-d H:i:s.u');

        $softWhere    = [];
        $softBindings = ['soft_ts' => $deletedAtStr];
        foreach ($meta->allIdColumns() as $pkCol) {
            $param                  = "soft_{$pkCol->columnName}";
            $softBindings[$param]   = $row[$pkCol->columnName];
            $softWhere[]            = "{$pkCol->columnName} = :{$param}";
        }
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
            $related = $refClass->getProperty($relationProperty)->getValue($entity);
            if ($related === null) {
                continue;
            }
            // hasOne: single entity; hasMany: iterable
            $candidates = is_iterable($related) ? $related : [$related];
            foreach ($candidates as $child) {
                if (!($child instanceof Entity)) {
                    continue;
                }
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

        $deleteWhere    = [];
        $deleteBindings = [];
        foreach ($meta->allIdColumns() as $pkCol) {
            $param                   = "del_{$pkCol->columnName}";
            $deleteBindings[$param]  = $row[$pkCol->columnName];
            $deleteWhere[]           = "{$pkCol->columnName} = :{$param}";
        }

        $this->connection->execute(
            sprintf('DELETE FROM %s WHERE %s', $meta->qualifiedTable(), implode(' AND ', $deleteWhere)),
            $deleteBindings,
        );

        $identity = $meta->extractIdentity($row);
        $this->identityMap->remove($meta->class, $identity);
    }

    private function fireCallbacks(Entity $entity, string $event): void
    {
        $meta = $this->metadata->get($entity::class);
        foreach ($meta->callbacksFor($event) as $method) {
            $entity->$method();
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

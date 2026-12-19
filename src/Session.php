<?php

declare(strict_types=1);

namespace KaririCode\ORM;

use KaririCode\ORM\Core\Connection\TransactionRollback;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Session as SessionContract;
use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Contract\Repository;
use KaririCode\ORM\Contract\UnitOfWork as UnitOfWorkContract;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\MissingTenantContextException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Exception\RetryNotAllowedException;

// ── Session ──────────────────────────────────────────────────────────

/**
 * The ORM's entry point for a request: repositories, staging of changes,
 * flush, transactions, relation loading and the active tenant, delegating
 * to RepositoryFactory, UnitOfWork, IdentityMap, TenantContext and
 * RelationLoader.
 *
 * flush() writes every staged change in one transaction; transactional()
 * runs an operation and the flush in one. setTenant() sets the tenant on
 * the TenantContext and on the connection, so the flush's own transaction
 * writes under it too. resetForRequest() clears the unit of work, the
 * IdentityMap, the tenant and the repository cache, keeping the
 * connection.
 *
 * Preconditions: one Session per request, job or coroutine, wired as below
 * with the same connection, metadata, hydrator and IdentityMap throughout.
 *
 * Thread-safety: request-scoped state; never shared concurrently.
 *
 * Side effects: database I/O on reads and flush().
 *
 * Example:
 *
 *     $connection  = new Connection(new ConnectionConfig(dsn: $dsn, username: $u, password: $p));
 *     $context     = new TenantContext();
 *     $metadata    = new MetadataRegistry(new AttributeReader());
 *     $hydrator    = new ReadonlyHydrator(new TypeRegistry());
 *     $identityMap = new IdentityMap();
 *     $uow         = new UnitOfWork($connection, $metadata, $identityMap, $hydrator,
 *         new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry());
 *     $loader      = (new RelationLoader($metadata, $hydrator, $identityMap, $connection))
 *         ->withUnitOfWork($uow);
 *     $tenantConn  = new TenantConnectionFactory($connection, $context);
 *     $repos       = new RepositoryFactory($tenantConn, $metadata, $hydrator,
 *         $identityMap, $uow, $loader);
 *     $session     = new Session($connection, $uow, $identityMap, $repos, $context, $loader);
 *
 * References: ADR-003, ADR-007, ADR-014; SPEC-001 §2, §4, §5.
 *
 * @api
 */
final class Session implements SessionContract
{
    public readonly UnitOfWorkContract $unitOfWork;

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly UnitOfWork         $uow,
        private readonly IdentityMap        $identityMap,
        private readonly RepositoryFactory  $repositories,
        public readonly TenantContext       $tenantContext,
        private readonly RelationLoader     $relationLoader,
    ) {
        // A fixed collaborator, exposed as a property (Spec V4.3.3 §18).
        $this->identityMap->bindContext($tenantContext);
        $this->unitOfWork = $uow;
    }

    // ── Session ──────────────────────────────────────────────────────────

    #[\Override]
    public function getRepository(string $entityClass): Repository
    {
        return $this->repositories->for($entityClass);
    }

    #[\Override]
    public function persist(Entity $entity): void
    {
        $this->uow->scheduleInsert($entity);
    }

    #[\Override]
    public function remove(Entity $entity): void
    {
        $this->uow->scheduleDelete($entity);
    }

    #[\Override]
    public function restore(Entity $entity): void
    {
        // Delegate to UoW so restore() is atomic with all other pending changes.
        // The actual UPDATE runs inside the flush() transaction (ADR-010).
        $this->uow->scheduleRestore($entity);
    }

    #[\Override]
    public function forceDelete(Entity $entity): void
    {
        $this->uow->scheduleForceDelete($entity);
    }

    #[\Override]
    public function flush(): void
    {
        $this->uow->flush();
    }

    /**
     * Wraps a callable in an explicit DB transaction.
     *
     * Execution order:
     *   1. BEGIN
     *   2. Execute $operation($this) — may call persist(), remove(), etc.
     *   3. Flush any pending UoW changes (including those added by $operation)
     *   4. COMMIT on success / ROLLBACK on exception
     *   5. After the COMMIT: the post-callbacks and postFlush listeners of
     *      every flush inside (DatabaseConnection::afterCommit())
     *
     * This mirrors Doctrine's wrapInTransaction(): the flush happens AFTER
     * the operation so that entities persisted inside $operation are
     * included in the same atomic transaction.
     *
     * @template R
     * @param callable(Session): R $operation
     * @return R
     */
    #[\Override]
    public function transactional(callable $operation): mixed
    {
        $this->connection->beginTransaction();
        try {
            $result = $operation($this);
            $this->uow->flush();
            $this->connection->commit();
            return $result;
        } catch (\Throwable $e) {
            // Guard: a failed COMMIT already ends the transaction server-side; an
            // unconditional rollBack() would throw and mask the original error.
            try {
                TransactionRollback::afterFailure($this->connection, $e);
            } finally {
                $this->clear();
            }
            throw $e;
        }
    }

    /**
     * Replay a complete, idempotent transaction after an explicit deadlock or serialization abort.
     * @template T
     * @param callable(Session): T $operation
     * @return T
     */
    public function retryTransaction(callable $operation, int $attempts = 3): mixed
    {
        if ($this->connection->inTransaction() || !$this->uow->isEmpty()) {
            throw RetryNotAllowedException::insideWork();
        }
        if ($attempts < 1 || $attempts > 10) {
            throw RetryNotAllowedException::attemptsOutOfRange();
        }
        for ($attempt = 1; ; ++$attempt) {
            $committed = false;
            try {
                return $this->transactional(function (Session $session) use (&$committed, $operation): mixed {
                    $this->connection->afterCommit(static function () use (&$committed): void {
                        $committed = true;
                    });

                    return $operation($session);
                });
            } catch (QueryException $error) {
                if ($committed || $attempt >= $attempts || !in_array(needle: $error->sqlState, haystack: ['40001', '40P01'], strict: true)) {
                    throw $error;
                }
                usleep(random_int(1000, 2000) * (1 << ($attempt - 1)));
            }
        }
    }

    /**
     * Eager-loads the given relations on a batch of entities.
     *
     * Issues one batched SELECT per relation — never N+1.
     *
     * @param list<Entity> $entities
     * @param list<string>          $relationNames
     */
    #[\Override]
    public function loadRelations(array $entities, array $relationNames): void
    {
        if ($entities === []) {
            return;
        }
        foreach ($relationNames as $relation) {
            $this->relationLoader->loadEager($entities, $relation);
        }
    }

    // ── Flush lifecycle observers ────────────────────────────────────────

    #[\Override]
    public function addFlushListener(FlushListener $listener): void
    {
        $this->uow->addFlushListener($listener);
    }

    #[\Override]
    public function removeFlushListener(FlushListener $listener): void
    {
        $this->uow->removeFlushListener($listener);
    }

    /** Detach the graph between batches. The tenant remains active. */
    public function clear(): void
    {
        $this->uow->reset();
        $this->identityMap->reset();
    }

    #[\Override]
    public function resetForRequest(): void
    {
        try {
            while ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
        } finally {
            $this->clear();
            $this->identityMap->telemetry?->reset();
            $this->tenantContext->clear();
            $this->connection->clearTenant();
            $this->repositories->reset();
        }
    }


    #[\Override]
    public function isDirty(Entity $entity): bool
    {
        return $this->uow->isDirty($entity);
    }

    #[\Override]
    public function stateOf(Entity $entity): EntityState
    {
        return $this->uow->stateOf($entity);
    }

    #[\Override]
    public function pendingChanges(): array
    {
        return $this->uow->pendingChanges();
    }

    /**
     * Resolve one request from a trusted tenant registry and release it on every exit.
     * @template R
     * @param \Closure(): ?string $resolve
     * @param callable(Session): R $operation
     * @return R
     */
    public function forTenant(\Closure $resolve, callable $operation): mixed
    {
        if ($this->connection->inTransaction() || !$this->uow->isEmpty() || $this->tenantContext->isActive()) {
            throw TenantBoundaryException::scopeNotFresh();
        }
        $this->connection->ensureConnected();
        try {
            $this->setTenant($resolve() ?? throw MissingTenantContextException::beforeRls());

            return $operation($this);
        } finally {
            $this->resetForRequest();
        }
    }

    // ── Tenant Context ───────────────────────────────────────────────────

    /**
     * Activates a tenant: repository reads of tenant-scoped entities and the
     * flush's writes run under it.
     *
     * Call it before using any #[Entity(rlsEnabled: true)] entity.
     */
    #[\Override]
    public function setTenant(string $tenantId): void
    {
        if ($this->connection->inTransaction() && $this->tenantContext->current() !== $tenantId) {
            throw TenantBoundaryException::switchInTransaction();
        }
        $this->tenantContext->set($tenantId);
        // The connection must know the tenant too: UnitOfWork flushes open their
        // own transactions, and RLS rejects writes without an active tenant.
        $this->connection->setTenantId($tenantId);
    }
}

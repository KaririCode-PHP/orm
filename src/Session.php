<?php

declare(strict_types=1);

namespace KaririCode\ORM;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Session as SessionContract;
use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Contract\Repository;
use KaririCode\ORM\Contract\UnitOfWork as UnitOfWorkContract;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Relation\RelationLoader;
use KaririCode\ORM\Repository\RepositoryFactory;
use KaririCode\ORM\Tenancy\TenantContext;
use KaririCode\ORM\UnitOfWork\UnitOfWork;

// ── Session ──────────────────────────────────────────────────────────

/**
 * Central ORM orchestrator — the single entry point for application code.
 *
 * Delegates to: RepositoryFactory (queries), UnitOfWork (persistence),
 * IdentityMap (caching), TenantContext (RLS), RelationLoader (relations).
 *
 * V4.1 additions: restore(), forceDelete(), loadRelations().
 *
 * Bootstrap example:
 *
 *   $config      = new ConnectionConfig($dsn, $user, $pass);
 *   $connection  = new Connection($config);
 *   $context     = new TenantContext();
 *   $tenantConn  = new TenantConnectionFactory($connection, $context);
 *   $metadata    = new MetadataRegistry(new AttributeReader());
 *   $hydrator    = new ReadonlyHydrator(new TypeRegistry());
 *   $identityMap = new IdentityMap();
 *   $comparer    = new SnapshotComparer($hydrator);
 *   $outbox      = new OutboxWriter();
 *   $behaviors   = new BehaviorRegistry();
 *   $behaviors->register(new TimestampableBehavior());
 *   $uow         = new UnitOfWork($connection, $metadata, $identityMap, $hydrator, $comparer, $outbox, $behaviors);
 *   $loader      = new RelationLoader($metadata, $hydrator, $identityMap, $connection);
 *   $repoFactory = new RepositoryFactory($connection, $tenantConn, $metadata, $hydrator, $identityMap, $uow, $loader);
 *   $em          = new Session($connection, $uow, $identityMap, $repoFactory, $context, $metadata, $hydrator, $loader);
 */
final class Session implements SessionContract
{
    public readonly UnitOfWorkContract $unitOfWork;

    // Kept for constructor compatibility (see parameter comments below)
    // @phpstan-ignore constructor.unusedParameter, constructor.unusedParameter
    public function __construct(
        private readonly DatabaseConnection        $connection,
        private readonly UnitOfWork        $uow,
        private readonly IdentityMap       $identityMap,
        private readonly RepositoryFactory $repositories,
        public readonly TenantContext     $tenantContext,
        // $metadata and $hydrator are unused since 4.6.0. They stay in the
        // signature (same names, types and order) so existing wiring and named
        // arguments keep working; removal is scheduled for the next major.
        MetadataRegistry                   $metadata,
        ReadonlyHydrator                   $hydrator,
        private readonly RelationLoader    $relationLoader,
    ) {
        // Colaborador fixo, exposto como propriedade (Spec V4.3.3 §18).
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
        // The actual UPDATE runs inside the flush() transaction (ADR-ORM-010 §4).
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
     *   2. Execute $operation() — may call persist(), remove(), etc.
     *   3. Flush any pending UoW changes (including those added by $operation)
     *   4. COMMIT on success / ROLLBACK on exception
     *
     * This mirrors Doctrine's transactional() semantics: the flush happens
     * AFTER the operation so that entities persisted inside $operation are
     * included in the same atomic transaction.
     */
    #[\Override]
    public function transactional(callable $operation): mixed
    {
        $this->connection->beginTransaction();
        try {
            $result = $operation();
            $this->uow->flush();
            $this->connection->commit();
            return $result;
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

    #[\Override]
    public function resetForRequest(): void
    {
        $this->uow->reset();
        $this->identityMap->reset();
        $this->tenantContext->clear();
        $this->connection->clearTenant();          // no tenant bleed into the next request
        $this->repositories->reset();
    }


    #[\Override]
    public function isDirty(Entity $entity): bool
    {
        return $this->uow->isDirty($entity);
    }

    #[\Override]
    public function pendingChanges(): array
    {
        return $this->uow->pendingChanges();
    }

    // ── Tenant Context ───────────────────────────────────────────────────

    /**
     * Sets the active tenant for RLS-enabled entities.
     *
     * Must be called before accessing any #[Entity(rlsEnabled: true)] entity.
     */
    #[\Override]
    public function setTenant(string $tenantId): void
    {
        $this->tenantContext->set($tenantId);
        // The connection must know the tenant too: UnitOfWork flushes open their
        // own transactions, and RLS rejects writes without an active tenant.
        $this->connection->setTenantId($tenantId);
    }

}

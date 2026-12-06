<?php

declare(strict_types=1);

namespace KaririCode\ORM\Repository;

use KaririCode\ORM\Cache\EntityCache;
use KaririCode\ORM\Cache\NullCache;
use KaririCode\ORM\Connection\TenantConnectionFactory;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Relation\RelationLoader;
use KaririCode\ORM\UnitOfWork\UnitOfWork;

// ── GenericRepository ────────────────────────────────────────────────

/**
 * Repository for an entity class without a repository of its own, built by
 * RepositoryFactory with the class passed in: all of AbstractRepository,
 * nothing more.
 *
 * It avoids eval() and anonymous classes, so it is visible to static
 * analysis and OPcache.
 *
 * Preconditions: RepositoryFactory builds it; application code asks the
 * Session for a repository instead.
 *
 * Thread-safety: as AbstractRepository.
 *
 * Side effects: as AbstractRepository.
 *
 * Example:
 *
 *     $session->getRepository(Tag::class)  // GenericRepository<Tag> when no TagRepository exists
 *
 * References: ADR-003; SPEC-001 §5.
 *
 * @template T of \KaririCode\ORM\Contract\Entity
 * @extends AbstractRepository<T>
 */
final class GenericRepository extends AbstractRepository
{
    /** @param class-string<T> $entityClass */
    public function __construct(
        private readonly string $entityClass,
        DatabaseConnection              $connection,
        TenantConnectionFactory $tenantFactory,
        MetadataRegistry        $metadata,
        ReadonlyHydrator        $hydrator,
        IdentityMap             $identityMap,
        UnitOfWork              $unitOfWork,
        RelationLoader          $relationLoader,
        ScopeRegistry           $scopeRegistry = new ScopeRegistry(),
        EntityCache             $cache = new NullCache(),
    ) {
        parent::__construct(
            connection: $connection,
            tenantFactory: $tenantFactory,
            metadata: $metadata,
            hydrator: $hydrator,
            identityMap: $identityMap,
            unitOfWork: $unitOfWork,
            relationLoader: $relationLoader,
            scopeRegistry: $scopeRegistry,
            cache: $cache,
        );
    }

    /** @return class-string<T> */
    #[\Override]
    protected function entityClass(): string
    {
        return $this->entityClass;
    }
}

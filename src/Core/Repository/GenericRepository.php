<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Repository;

use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;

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
 *
 * @api
 */
final class GenericRepository extends AbstractRepository
{
    /** @param class-string<T> $entityClass */
    public function __construct(
        private readonly string $entityClass,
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

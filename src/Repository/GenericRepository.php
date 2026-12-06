<?php

declare(strict_types=1);

namespace KaririCode\ORM\Repository;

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
 * Runtime-constructed repository for entities that have no hand-written
 * concrete repository class.
 *
 * Produced exclusively by RepositoryFactory when neither an explicit
 * registration nor a convention-based class is found.
 * Static-analysis and opcache-safe — no eval(), no anonymous classes.
 *
 * Application code never instantiates this directly.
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
    ) {
        parent::__construct(
            $connection,
            $tenantFactory,
            $metadata,
            $hydrator,
            $identityMap,
            $unitOfWork,
            $relationLoader,
            $scopeRegistry,
        );
    }

    /** @return class-string<T> */
    #[\Override]
    protected function entityClass(): string
    {
        return $this->entityClass;
    }
}

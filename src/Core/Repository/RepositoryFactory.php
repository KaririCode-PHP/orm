<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Repository;

use KaririCode\ORM\Exception\InvalidRepositoryClassException;
use KaririCode\ORM\Exception\EntityClassNotFoundException;
use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Repository;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;

// ── RepositoryFactory ────────────────────────────────────────────────

/**
 * Gives the repository of an entity class, building it once per session:
 * the registered class, else {EntityNamespace}\Repository\{Class}Repository,
 * else a GenericRepository.
 *
 * register() and the naming convention both require a subclass of
 * AbstractRepository (InvalidRepositoryClassException); an unknown entity class
 * throws 5311. Every repository receives the tenant connection factory,
 * metadata, hydrator, IdentityMap, unit of work, relation loader, scope
 * registry and second-level cache. reset() forgets the built
 * instances.
 *
 * Preconditions: register classes before the first for().
 *
 * Thread-safety: request-scoped cache; Session::resetForRequest() resets it.
 *
 * Side effects: none beyond its cache.
 *
 * Example: `$factory->register(Order::class, OrderRepository::class);`
 *
 * References: ADR-003; SPEC-001 §5.
 *
 * @api
 */
final class RepositoryFactory
{
    /** @var array<class-string<Entity>, class-string<AbstractRepository<Entity>>> */
    private array $registrations = [];

    /** @var array<class-string<Entity>, AbstractRepository<Entity>> */
    private array $instanceCache = [];

    public function __construct(
        private readonly TenantConnectionFactory $tenantFactory,
        private readonly MetadataRegistry        $metadata,
        private readonly ReadonlyHydrator        $hydrator,
        private readonly IdentityMap             $identityMap,
        private readonly UnitOfWork              $unitOfWork,
        private readonly RelationLoader          $relationLoader,
        private readonly ScopeRegistry           $scopeRegistry = new ScopeRegistry(),
        private readonly EntityCache             $cache = new NullCache(),
    ) {}

    /**
     * @param class-string<Entity> $entityClass
     * @param class-string         $repositoryClass must extend AbstractRepository
     */
    public function register(string $entityClass, string $repositoryClass): void
    {
        if (!is_a(object_or_class: $repositoryClass, class: AbstractRepository::class, allow_string: true)) {
            throw InvalidRepositoryClassException::named($repositoryClass);
        }
        $this->registrations[$entityClass] = $repositoryClass;
    }

    /**
     * @template T of Entity
     * @param class-string<T> $entityClass
     * @return Repository<T>
     *
     * @psalm-suppress InvalidReturnType see the cache note in the body
     */
    public function for(string $entityClass): Repository
    {
        // The cache is keyed by entity class: register() and build() pair each repository with the class it serves.
        /** @psalm-suppress InvalidReturnStatement */
        // @phpstan-ignore return.type (see above)
        return $this->instanceCache[$entityClass] ??= $this->build($entityClass);
    }

    public function reset(): void
    {
        $this->instanceCache = [];
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * @param class-string<Entity> $entityClass
     * @return AbstractRepository<Entity>
     */
    private function build(string $entityClass): AbstractRepository
    {
        if (!class_exists($entityClass)) {
            throw EntityClassNotFoundException::named($entityClass);
        }

        $repoClass = $this->resolveClass($entityClass);

        if ($repoClass === GenericRepository::class) {
            return new GenericRepository(
                entityClass: $entityClass,
                tenantFactory: $this->tenantFactory,
                metadata: $this->metadata,
                hydrator: $this->hydrator,
                identityMap: $this->identityMap,
                unitOfWork: $this->unitOfWork,
                relationLoader: $this->relationLoader,
                scopeRegistry: $this->scopeRegistry,
                cache: $this->cache,
            );
        }

        /** @psalm-suppress UnsafeInstantiation subclasses keep AbstractRepository's constructor (its class docblock) */
        return new $repoClass(
            tenantFactory: $this->tenantFactory,
            metadata: $this->metadata,
            hydrator: $this->hydrator,
            identityMap: $this->identityMap,
            unitOfWork: $this->unitOfWork,
            relationLoader: $this->relationLoader,
            scopeRegistry: $this->scopeRegistry,
            cache: $this->cache,
        );
    }

    /**
     * @param class-string<Entity> $entityClass
     * @return class-string<AbstractRepository<Entity>>
     */
    private function resolveClass(string $entityClass): string
    {
        if (isset($this->registrations[$entityClass])) {
            return $this->registrations[$entityClass];
        }

        $parts     = explode('\\', $entityClass);
        $className = array_pop($parts);
        $candidate = implode('\\', $parts) . '\\Repository\\' . $className . 'Repository';

        if (class_exists($candidate)) {
            // A class named like a repository but not one is a mistake, not a fallback.
            if (!is_a(object_or_class: $candidate, class: AbstractRepository::class, allow_string: true)) {
                throw InvalidRepositoryClassException::named($candidate);
            }
            return $candidate;
        }

        return GenericRepository::class;
    }
}

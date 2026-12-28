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
 * use KaririCode\ORM\Core\Repository\AbstractRepository;
 * use KaririCode\ORM\Core\Repository\RepositoryFactory;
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
 * final class OrderRepository extends AbstractRepository
 * {
 *     protected function entityClass(): string
 *     {
 *         return Order::class;
 *     }
 *
 *     public function findOpen(): array
 *     {
 *         return $this->query("SELECT * FROM orders WHERE status = 'open'");
 *     }
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
 * $db->execute("INSERT INTO orders VALUES (1, 'open'), (2, 'shipped')");
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $map = new IdentityMap();
 * $comparer = new SnapshotComparer($hydrator);
 * $uow = new UnitOfWork(
 *     $db, $metadata, $map, $hydrator, $comparer, new OutboxWriter(), new BehaviorRegistry(),
 * );
 * $loader = (new RelationLoader($metadata, $hydrator, $map, $db))->withUnitOfWork($uow);
 * $tenants = new TenantConnectionFactory($db, $context = new TenantContext());
 * $repositories = new RepositoryFactory($tenants, $metadata, $hydrator, $map, $uow, $loader);
 *
 * $repositories->register(Order::class, OrderRepository::class);
 * $orders = $repositories->for(Order::class);
 *
 * assert($orders instanceof OrderRepository && $orders === $repositories->for(Order::class));
 * ```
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

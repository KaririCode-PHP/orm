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
 * use KaririCode\ORM\Core\Repository\GenericRepository;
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
 * $orders = $repositories->for(Order::class);   // no OrderRepository class exists
 *
 * assert($orders instanceof GenericRepository);
 * assert($orders->get(2)->status === 'shipped');
 * ```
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

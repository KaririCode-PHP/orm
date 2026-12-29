<?php

declare(strict_types=1);

namespace KaririCode\ORM\Provider;

use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Behavior\BlameableBehavior;
use KaririCode\ORM\Core\Behavior\TimestampableBehavior;
use KaririCode\ORM\Core\Behavior\UserContext;
use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Core\Cache\SharedEntityCache;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\QueryLogger;
use KaririCode\ORM\Contract\Session as SessionContract;
use KaririCode\ORM\Exception\ServiceBindingException;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Logging\ApplicationLogQueryLogger;
use KaririCode\ORM\Core\Logging\OrmTelemetry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Session;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

// ── OrmServiceProvider ───────────────────────────────────────────────

/**
 * Wires the ORM into any kariricode/contract BindableContainer: the
 * connection, the metadata, the hydrator, the IdentityMap, the unit of
 * work, the relation loader, the repositories, the Session and
 * BulkOperator, as singletons resolved on first use. The first use of the
 * connection opens it, so a database that is away stops only what uses it.
 *
 * It reads optional services from the container when they are bound, by
 * their PSR interfaces (kariricode/contract ADR-001, PSR first): a PSR-20
 * clock for the behaviors and the stamps (UtcClock otherwise), a PSR-3
 * logger for the statements (ApplicationLogQueryLogger; the ORM's own QueryLogger
 * wins when it is bound), a PSR-16 cache for the second-level cache of the
 * #[Cacheable] entities (NullCache otherwise), and a UserContext, which
 * adds BlameableBehavior to TimestampableBehavior. Bind EntityCache after
 * registering the provider to use another cache, SecondLevelCache say.
 *
 * Preconditions: the closure returns the ConnectionConfig; it runs once,
 * when the connection is first resolved. The Session is request-scoped
 * state: a long-running worker calls Session::resetForRequest() between
 * requests (SPEC-001 §2).
 *
 * Thread-safety: register() only binds; the services follow their own
 * rules.
 *
 * Side effects: binds services in the container.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Contract\DI\BindableContainer;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Provider\OrmServiceProvider;
 * use KaririCode\ORM\Session;
 *
 * $container = new class implements BindableContainer {
 *     private array $bindings = [];
 *     private array $services = [];
 *     public function get(string $id): mixed
 *     {
 *         return $this->services[$id] ??= ($this->bindings[$id])();
 *     }
 *     public function has(string $id): bool { return isset($this->bindings[$id]); }
 *     public function bind(
 *         string $abstract, callable|string|null $concrete, bool $singleton = false,
 *     ): void
 *     {
 *         $this->bindings[$abstract] = $concrete;
 *     }
 *     public function instance(string $abstract, mixed $value): void
 *     {
 *         $this->services[$abstract] = $value;
 *     }
 * };
 *
 * (new OrmServiceProvider(static fn () => new ConnectionConfig('sqlite::memory:', '', '')))
 *     ->register($container);
 * $session = $container->get(Session::class);
 * $session->setTenant('acme');
 *
 * assert($session->tenantContext->current() === 'acme');
 * ```
 *
 * References: ADR-020; kariricode/contract DI\ServiceProvider (ADR-005);
 * PSR-3, PSR-16, PSR-20.
 *
 * @api
 */
final class OrmServiceProvider implements ServiceProvider
{
    /** @param \Closure(): ConnectionConfig $config runs once, on first resolution */
    public function __construct(
        private readonly \Closure $config,
    ) {}

    #[\Override]
    public function register(BindableContainer $container): void
    {
        $container->bind(abstract: ConnectionConfig::class, concrete: $this->config, singleton: true);
        $container->bind(abstract: Connection::class, concrete: static fn(): Connection => self::connection($container), singleton: true);
        $container->bind(abstract: DatabaseConnection::class, concrete: static fn(): DatabaseConnection => self::resolve($container, Connection::class), singleton: true);
        $container->bind(abstract: TenantContext::class, concrete: static fn(): TenantContext => new TenantContext(), singleton: true);
        $container->bind(abstract: MetadataRegistry::class, concrete: static fn(): MetadataRegistry => new MetadataRegistry(new AttributeReader()), singleton: true);
        $container->bind(abstract: ReadonlyHydrator::class, concrete: static fn(): ReadonlyHydrator => new ReadonlyHydrator(new TypeRegistry()), singleton: true);
        $container->bind(abstract: IdentityMap::class, concrete: static fn(): IdentityMap => new IdentityMap(self::telemetry($container)), singleton: true);
        $container->bind(abstract: EntityCache::class, concrete: static fn(): EntityCache => self::entityCache($container), singleton: true);
        $container->bind(abstract: BehaviorRegistry::class, concrete: static fn(): BehaviorRegistry => self::behaviors($container), singleton: true);
        $container->bind(abstract: UnitOfWork::class, concrete: static fn(): UnitOfWork => self::unitOfWork($container), singleton: true);
        $container->bind(abstract: RelationLoader::class, concrete: static fn(): RelationLoader => self::relationLoader($container), singleton: true);
        $container->bind(abstract: RepositoryFactory::class, concrete: static fn(): RepositoryFactory => self::repositories($container), singleton: true);
        $container->bind(abstract: Session::class, concrete: static fn(): Session => self::session($container), singleton: true);
        $container->bind(abstract: SessionContract::class, concrete: static fn(): SessionContract => self::resolve($container, Session::class), singleton: true);
        $container->bind(abstract: BulkOperator::class, concrete: static fn(): BulkOperator => self::bulkOperator($container), singleton: true);
    }

    #[\Override]
    public function boot(): void {}

    // ── Private ──────────────────────────────────────────────────────────

    /** A connection that its first use opens: the constructor connects, and a service that only needs it does not. */
    private static function connection(BindableContainer $container): Connection
    {
        $config = self::resolve($container, ConnectionConfig::class);
        $logger = self::queryLogger($container);
        $class  = new \ReflectionClass(Connection::class);
        $opens  = $class->getConstructor();

        return $class->newLazyGhost(static function (Connection $connection) use ($opens, $config, $logger): void {
            $opens?->invokeArgs($connection, ['config' => $config, 'queryLogger' => $logger]);
        });
    }

    private static function unitOfWork(BindableContainer $container): UnitOfWork
    {
        $hydrator = self::resolve($container, ReadonlyHydrator::class);

        return new UnitOfWork(
            connection: self::resolve($container, DatabaseConnection::class),
            metadata: self::resolve($container, MetadataRegistry::class),
            identityMap: self::resolve($container, IdentityMap::class),
            hydrator: $hydrator,
            comparer: new SnapshotComparer($hydrator),
            outbox: new OutboxWriter(),
            behaviors: self::resolve($container, BehaviorRegistry::class),
            cache: self::resolve($container, EntityCache::class),
            clock: self::clock($container),
        );
    }

    private static function relationLoader(BindableContainer $container): RelationLoader
    {
        $loader = new RelationLoader(
            metadata: self::resolve($container, MetadataRegistry::class),
            hydrator: self::resolve($container, ReadonlyHydrator::class),
            identityMap: self::resolve($container, IdentityMap::class),
            connection: self::resolve($container, DatabaseConnection::class),
        );

        return $loader->withUnitOfWork(self::resolve($container, UnitOfWork::class));
    }

    private static function repositories(BindableContainer $container): RepositoryFactory
    {
        return new RepositoryFactory(
            tenantFactory: new TenantConnectionFactory(self::resolve($container, DatabaseConnection::class), self::resolve($container, TenantContext::class)),
            metadata: self::resolve($container, MetadataRegistry::class),
            hydrator: self::resolve($container, ReadonlyHydrator::class),
            identityMap: self::resolve($container, IdentityMap::class),
            unitOfWork: self::resolve($container, UnitOfWork::class),
            relationLoader: self::resolve($container, RelationLoader::class),
            cache: self::resolve($container, EntityCache::class),
        );
    }

    private static function session(BindableContainer $container): Session
    {
        return new Session(
            connection: self::resolve($container, DatabaseConnection::class),
            uow: self::resolve($container, UnitOfWork::class),
            identityMap: self::resolve($container, IdentityMap::class),
            repositories: self::resolve($container, RepositoryFactory::class),
            tenantContext: self::resolve($container, TenantContext::class),
            relationLoader: self::resolve($container, RelationLoader::class),
        );
    }

    private static function bulkOperator(BindableContainer $container): BulkOperator
    {
        $bulk = new BulkOperator(
            connection: self::resolve($container, DatabaseConnection::class),
            metadata: self::resolve($container, MetadataRegistry::class),
            hydrator: self::resolve($container, ReadonlyHydrator::class),
        );

        return $bulk->withCache(self::resolve($container, EntityCache::class));
    }

    /** The ORM's QueryLogger when bound, else a PSR-3 logger through ApplicationLogQueryLogger, else none. */
    private static function queryLogger(BindableContainer $container): ?QueryLogger
    {
        $logger = self::optional($container, LoggerInterface::class);

        return self::optional($container, QueryLogger::class) ?? self::telemetry($container) ?? ($logger !== null ? new ApplicationLogQueryLogger($logger) : null);
    }

    private static function telemetry(BindableContainer $container): ?OrmTelemetry
    {
        $telemetry = self::optional($container, OrmTelemetry::class);

        return $telemetry?->isEnabled() === true ? $telemetry : null;
    }

    private static function entityCache(BindableContainer $container): EntityCache
    {
        $psr16 = self::optional($container, CacheInterface::class);

        return $psr16 !== null ? new SharedEntityCache($psr16, self::resolve($container, MetadataRegistry::class)) : new NullCache();
    }

    private static function behaviors(BindableContainer $container): BehaviorRegistry
    {
        $behaviors = new BehaviorRegistry();
        $behaviors->register(new TimestampableBehavior(self::clock($container)));
        $user = self::optional($container, UserContext::class);
        if ($user !== null) {
            $behaviors->register(new BlameableBehavior($user));
        }

        return $behaviors;
    }

    private static function clock(BindableContainer $container): ClockInterface
    {
        return self::optional($container, ClockInterface::class) ?? new UtcClock();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T|null
     */
    private static function optional(BindableContainer $container, string $id): ?object
    {
        return $container->has($id) ? self::resolve($container, $id) : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function resolve(BindableContainer $container, string $id): object
    {
        return self::typed(service: $container->get($id), id: $id);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function typed(mixed $service, string $id): object
    {
        return $service instanceof $id ? $service : throw ServiceBindingException::invalidBinding($id);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Repository;

use KaririCode\ORM\Exception\UnsupportedLockException;
use KaririCode\ORM\Exception\NoActiveTransactionException;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\InvalidRepositoryClassException;
use KaririCode\ORM\Exception\InvalidCompositeIdException;
use KaririCode\ORM\Exception\EntityNotFoundByIdException;
use KaririCode\ORM\Exception\CompositeKeyNotSupportedException;
use KaririCode\ORM\Core\Cache\EntityCache;
use KaririCode\ORM\Core\Cache\NullCache;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Repository;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Exception\InvalidChunkSizeException;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Pagination\CompositeCursorPage;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Core\Query\OrderBy;
use KaririCode\ORM\Core\Query\QueryBuilder;
use KaririCode\ORM\Core\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Core\Specification\RawFragmentSpecification;
use KaririCode\ORM\Exception\UnsafeQueryException;

// ── AbstractRepository ───────────────────────────────────────────────

/**
 * Base of every repository: finds by id or Specification, keyset
 * pagination, streaming, counting, relation loading and staging of saves
 * and removals, for one entity class.
 *
 * Reads apply, in order, the soft-delete filter (unless withTrashed()), the
 * tenant predicate on every database for tenant-scoped entities,
 * the registered scopes (minus withoutScope()) and the Specification; they
 * run in a tenant transaction and hydrate managed instances, reusing those
 * already in the IdentityMap. find() by id applies the soft-delete filter
 * and the tenant predicate, not scopes. stream() yields rows one by one
 * without loading the whole result.
 *
 * Preconditions: subclasses implement entityClass() and keep this
 * constructor's signature, which RepositoryFactory calls; query() runs raw
 * SQL with no filter added and refuses a tenant-scoped entity; lock()
 * needs an open transaction on PostgreSQL or MySQL.
 *
 * Thread-safety: request-scoped (shares the session's unit of work and
 * IdentityMap); withTrashed() and withoutScope() return copies.
 *
 * Side effects: database reads; save() and remove() stage changes for
 * Session::flush().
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
 *
 * $orders = new OrderRepository($tenants, $metadata, $hydrator, $map, $uow, $loader);
 *
 * assert($orders->count() === 2);
 * assert($orders->findOpen()[0]->id === 1);
 * ```
 *
 * References: ADR-003, ADR-007, ADR-009, ADR-010; SPEC-001 §5.
 *
 * @template T of Entity
 * @implements Repository<T>
 *
 * @api
 */
abstract class AbstractRepository implements Repository
{
    private readonly ClassMetadata $classMetadata;
    private bool $includeTrashed = false;
    /** @var list<class-string<\KaririCode\ORM\Contract\QueryScope>> */
    private array $suppressedScopes = [];

    public function __construct(
        private readonly TenantConnectionFactory $tenantFactory,
        private readonly MetadataRegistry        $metadata,
        private readonly ReadonlyHydrator        $hydrator,
        private readonly IdentityMap             $identityMap,
        private readonly UnitOfWork              $unitOfWork,
        private readonly RelationLoader          $relationLoader,
        private readonly ScopeRegistry           $scopeRegistry = new ScopeRegistry(),
        private readonly EntityCache             $cache = new NullCache(),
    ) {
        $this->classMetadata = $metadata->get($this->entityClass());
    }

    // ── Abstract ─────────────────────────────────────────────────────────

    /** @return class-string<T> */
    abstract protected function entityClass(): string;

    // ── Repository ───────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private function cachedRow(mixed $id): ?array
    {
        $telemetry = $this->identityMap->telemetry;
        $start = $telemetry === null ? 0 : hrtime(true);
        $row = $this->cache->get($this->classMetadata->identityClass(), $id);
        $telemetry?->record($row === null ? 'orm.cache.miss' : 'orm.cache.hit', (hrtime(true) - $start) / 1_000_000);

        return $row;
    }

    /**
     * Keyset scan of detached scalar and embedded values. No graph loading,
     * lifecycle callbacks or identity retention. One page per transaction.
     *
     * @return \Generator<int, T>
     */
    public function scan(int $size = 500, ?Specification $specification = null): \Generator
    {
        if ($size < 1) {
            throw InvalidChunkSizeException::sizeBelowOne();
        }
        if ($this->classMetadata->isCompositePk()) {
            throw CompositeKeyNotSupportedException::inOperation('scan', $this->classMetadata->class);
        }
        $generation = $this->identityMap->generation;
        $column = $this->classMetadata->idColumn->columnName;
        $last = null;
        do {
            $this->identityMap->assertCurrent($generation);
            $query = $this->buildQuery($specification)->orderBy(OrderBy::asc($column))->limit($size);
            if ($last !== null) {
                $query = $query->andWhere(property: $column, operator: '>', value: $last);
            }
            $fragment = $query->build();
            $rows = $this->tenantFactory->withTenantTransaction(
                rlsRequired: $this->classMetadata->rlsEnabled,
                operation: static fn(DatabaseConnection $db): array => $db->fetchAll($fragment->sql, $fragment->bindings),
            );
            foreach ($rows as $row) {
                $this->identityMap->assertCurrent($generation);
                $last = \KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue::scalar($row[$column] ?? null, 'cursor');
                yield $this->typed($this->hydrator->hydrate($this->metadata->forRow($this->classMetadata, $row), $row));
            }
        } while (count($rows) === $size);
    }

    /**
     * Lock by identity even on a cache hit. False means missing or skipped.
     *
     * @throws NoActiveTransactionException outside a transaction
     * @throws UnsupportedLockException     on a driver other than PostgreSQL and MySQL
     * @throws \KaririCode\ORM\Exception\OrmException when the read fails, for example after the lock
     *         timeout of the database (5221) or without an active tenant (5271)
     */
    public function lock(mixed $id, bool $skipLocked = false): bool
    {
        $connection = $this->tenantFactory->get($this->classMetadata->rlsEnabled);
        if (!$connection->inTransaction()) {
            throw NoActiveTransactionException::toEnd();
        }
        if (!in_array(needle: $connection->driverName(), haystack: ['pgsql', 'mysql'], strict: true)) {
            throw UnsupportedLockException::onDriver();
        }
        [$sql, $bindings] = $this->findQuery($id);
        $sql .= $skipLocked ? ' FOR UPDATE SKIP LOCKED' : ' FOR UPDATE';

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: static fn(DatabaseConnection $db): bool => $db->fetchOne($sql, $bindings) !== null,
        );
    }

    #[\Override]
    public function find(mixed $id): ?Entity
    {
        $this->tenantFragment();
        $cached = $this->cachedEntity($id);

        // A ghost nobody has read yet: its row is selected below and fills it
        if ($cached !== null && !(new \ReflectionClass($cached))->isUninitializedLazyObject($cached)) {
            if (!$this->isTrashedInThisCycle($cached)) {
                $this->unitOfWork->trackKnown($cached);

                return $this->ofEntityClass($cached);
            }

            $this->identityMap->remove($this->classMetadata->identityClass(), $id);
            return null;
        }

        return $this->readEntity($id);
    }

    private function cachedEntity(mixed $id): ?Entity
    {
        $telemetry = $this->identityMap->telemetry;
        $start = $telemetry === null ? 0 : hrtime(true);
        $cached = $this->identityMap->get($this->classMetadata->identityClass(), $id);
        $telemetry?->record($cached === null ? 'orm.identity.miss' : 'orm.identity.hit', (hrtime(true) - $start) / 1_000_000);

        return $cached;
    }

    /** @return T|null */
    private function readEntity(mixed $id): ?Entity
    {
        // Second-level cache: a row cached by an earlier find(), hydrated like a database row. Not inside a
        // transaction: a row read there may be rolled back, and a cached one is older than its changes, as
        // the eviction waits for the commit
        $cacheable = $this->classMetadata->isCacheable() && !$this->includeTrashed && !$this->tenantFactory->get()->inTransaction();
        // Keyed by the hierarchy's root, like the IdentityMap: the row may be of another class
        $cachedRow = $cacheable ? $this->cachedRow($id) : null;
        if ($cachedRow !== null) {
            return $this->ofEntityClass($this->hydrateRow($cachedRow));
        }

        [$sql, $findBindings] = $this->findQuery($id);

        $row = $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: static fn(DatabaseConnection $conn): ?array => $conn->fetchOne($sql, $findBindings),
        );
        if ($row === null) {
            // The row is gone: a ghost of it must not answer later lookups
            $this->identityMap->remove($this->classMetadata->identityClass(), $id);

            return null;
        }

        if ($cacheable) {
            $this->cache->set(class: $this->classMetadata->identityClass(), id: $id, row: $row, ttl: $this->classMetadata->cacheTtl);
        }

        return $this->typed($this->hydrateRow($row));
    }

    /**
     * Whether an entity found in the IdentityMap was soft-deleted during this
     * request cycle: executeSoftDelete stamps the deleted_at property in memory
     * after flush, and returning a deleted entity from the cache would violate
     * the caller's expectations. withTrashed() turns the check off.
     */
    private function isTrashedInThisCycle(Entity $cached): bool
    {
        $softCol = $this->classMetadata->softDeleteColumn;
        if ($softCol === null || $this->includeTrashed) {
            return false;
        }

        $propName = $this->classMetadata->propertyForColumn($softCol);
        $ref      = new \ReflectionClass($cached);

        return $propName !== null
            && $ref->hasProperty($propName)
            && $ref->getProperty($propName)->getValue($cached) !== null;
    }

    /**
     * The SELECT for one id: a scalar for a single-column PK, an array keyed by
     * column or property name for a composite PK.
     *
     * @return array{string, array<string, mixed>}
     */
    private function findQuery(mixed $id): array
    {
        if ($this->classMetadata->isCompositePk()) {
            // $id must be an associative array: ['col1' => val1, 'col2' => val2]
            if (!is_array($id)) {
                throw InvalidCompositeIdException::forEntity($this->classMetadata->class);
            }
            $pkCols       = $this->classMetadata->compositeIdColumns;
            $whereParts   = array_map(static fn(ColumnMetadata $col): string => "{$col->columnName} = :pk_{$col->columnName}", $pkCols);
            $findBindings = array_combine(
                array_map(static fn(ColumnMetadata $col): string => "pk_{$col->columnName}", $pkCols),
                array_map(fn(ColumnMetadata $col): mixed => $id[$col->columnName]
                    ?? $id[$col->propertyName]
                    ?? throw InvalidCompositeIdException::forEntity($this->classMetadata->class), $pkCols),
            );
        } else {
            $whereParts   = ["{$this->classMetadata->idColumn->columnName} = :pk_id"];
            $findBindings = ['pk_id' => $id];
        }

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s',
            $this->classMetadata->qualifiedTable(),
            implode(' AND ', $whereParts),
        );

        if ($this->classMetadata->isSoftDeletable() && !$this->includeTrashed) {
            $sql .= " AND {$this->classMetadata->softDeleteColumn} IS NULL";
        }

        // A known id must not reach another tenant's row, nor a subclass another class's
        $bindingSets = [$findBindings];
        foreach ([$this->tenantFragment(), $this->discriminatorFragment()] as $fragment) {
            if ($fragment !== null) {
                $sql          .= " AND {$fragment->sql}";
                $bindingSets[] = $fragment->bindings;
            }
        }
        $findBindings = array_merge(...$bindingSets);

        return [$sql, $findBindings];
    }

    #[\Override]
    public function get(mixed $id): Entity
    {
        return $this->find($id)
            ?? throw EntityNotFoundByIdException::forId($this->classMetadata->class, $id);
    }

    #[\Override]
    public function findAll(?Specification $specification = null): array
    {
        $frag = $this->buildQuery($specification)->build();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): array {
                $rows = $conn->fetchAll($frag->sql, $frag->bindings);
                return array_map($this->typed(...), $this->hydrateRows($rows));
            },
        );
    }

    #[\Override]
    public function findOne(Specification $specification): ?Entity
    {
        $frag = $this->buildQuery($specification)->limit(1)->build();

        $entity = $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): ?Entity {
                $row = $conn->fetchOne($frag->sql, $frag->bindings);
                return $row !== null ? $this->hydrateRow($row) : null;
            },
        );

        return $entity !== null ? $this->typed($entity) : null;
    }

    #[\Override]
    public function paginate(
        ?Specification $specification,
        int $limit,
        ?string $cursor = null,
    ): CursorPage {
        if ($limit < 1) {
            throw InvalidChunkSizeException::limitBelowOne();
        }
        if ($this->classMetadata->isCompositePk()) {
            throw CompositeKeyNotSupportedException::inOperation('paginate', $this->classMetadata->class);
        }

        $qb = $this->buildQuery($specification)
            ->orderBy(OrderBy::asc($this->classMetadata->idColumn->columnName));

        if ($cursor !== null) {
            // The cursor is client-controlled. Only the primary-key column that the
            // server encoded may be read from it — accepting arbitrary keys would let
            // a client compare ANY column (even unexposed ones) through pagination.
            $cursorIdCol = $this->classMetadata->idColumn->columnName;
            $cursorData  = CompositeCursorPage::decodeCursor($cursor);
            if (array_keys($cursorData) !== [$cursorIdCol] || !is_scalar($cursorData[$cursorIdCol])) {
                throw InvalidCursorException::malformed();
            }
            $qb = $qb->andWhere(property: $cursorIdCol, operator: '>', value: $cursorData[$cursorIdCol]);
        }

        $frag  = $qb->limit($limit === PHP_INT_MAX ? $limit : $limit + 1)->build();
        $idCol = $this->classMetadata->idColumn->columnName;

        /** @var CursorPage<T> $page The closure's return type cannot carry the template T, so PHPStan and Psalm read CursorPage<Entity> (E-077). */
        $page = $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag, $limit, $idCol): CursorPage {
                $rows = $conn->fetchAll($frag->sql, $frag->bindings);
                // The lookahead row must never enter the managed graph through pagination.
                $hasMore = count($rows) > $limit;
                if ($hasMore) {
                    array_pop($rows);
                }

                return CursorPage::fromVisible(
                    items: $this->hydrateRows($rows),
                    limit: $limit,
                    hasMore: $hasMore,
                    cursorExtractor: function (Entity $entity) use ($idCol): array {
                        $row = $this->hydrator->extract($this->classMetadata, $entity);
                        return [$idCol => $row[$idCol]];
                    },
                );
            },
        );

        return $page;
    }

    #[\Override]
    public function save(Entity $entity): void
    {
        $row = $this->hydrator->extract($this->classMetadata, $entity);

        if ($this->isKnown($this->classMetadata->extractIdentity($row))) {
            $this->unitOfWork->scheduleUpdate($entity);
        } else {
            $this->unitOfWork->scheduleInsert($entity);
        }
    }

    #[\Override]
    public function remove(Entity $entity): void
    {
        $this->unitOfWork->scheduleDelete($entity);
    }

    #[\Override]
    public function count(?Specification $specification = null): int
    {
        $frag = $this->buildQuery($specification)->buildCount();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): int {
                $row = $conn->fetchOne($frag->sql, $frag->bindings);
                return (int) filter_var($row['cnt'] ?? 0, FILTER_VALIDATE_INT);
            },
        );
    }

    // ── V4.1 additions ───────────────────────────────────────────────────

    /**
     * Eager-loads the given relations for a set of entities in batch.
     *
     * Issues one SELECT per relation — never N+1.
     *
     * @param list<T>      $entities
     * @param list<string> $relationNames
     * @return list<T>
     */
    public function withRelations(array $entities, array $relationNames): array
    {
        if ($entities === []) {
            return [];
        }
        foreach ($relationNames as $relation) {
            $this->relationLoader->loadEager($entities, $relation);
        }
        return $entities;
    }

    /**
     * Returns a clone of this repository that includes soft-deleted rows.
     *
     * Usage:
     *   $all = $repo->withTrashed()->findAll();
     */
    public function withTrashed(): static
    {
        $clone                = clone $this;
        $clone->includeTrashed = true;
        return $clone;
    }

    /**
     * Returns a clone of this repository with a specific global scope suppressed.
     *
     * Useful for admin queries that intentionally bypass a registered scope,
     * e.g. a BackofficeUserRepository that needs all tenants' data.
     *
     * @param class-string<\KaririCode\ORM\Contract\QueryScope> $scopeClass
     */
    public function withoutScope(string $scopeClass): static
    {
        $clone                  = clone $this;
        $clone->suppressedScopes = [...$this->suppressedScopes, $scopeClass];
        return $clone;
    }

    /**
     * Returns a Generator yielding one hydrated entity per row.
     *
     * Never loads the full result set into memory — safe for 100k+ row iteration
     * (ETL pipelines, batch jobs, data exports).
     *
     * Entities yielded from stream() are NOT tracked by UnitOfWork (their
     * postLoad still runs). Use this for read-only iteration only — calling save() on a streamed
     * entity will schedule an INSERT, not an UPDATE (SPEC-001 §5.2).
     *
     * RLS isolation: for #[Entity(rlsEnabled: true)] entities a transaction is
     * opened and the tenant parameter activated before the cursor is executed.
     * The transaction is committed when the generator is exhausted and rolled back
     * on exception. When breaking early, release the generator in finally.
     * For bounded driver buffers and no associations, use scan().
     *
     * @return \Generator<int, T>
     */
    public function stream(?Specification $specification = null): \Generator
    {
        $frag = $this->buildQuery($specification)->build();
        $rlsRequired = $this->classMetadata->rlsEnabled;

        $generation = $this->identityMap->generation;
        $conn      = $this->tenantFactory->openStreamTransaction($rlsRequired);
        $committed = false;
        try {
            foreach ($conn->fetchGenerator($frag->sql, $frag->bindings) as $row) {
                $this->identityMap->assertCurrent($generation);
                $entity = $this->hydrator->hydrate($this->metadata->forRow($this->classMetadata, $row), $row);
                $this->relationLoader->attachRelations([$entity]);
                $this->unitOfWork->postLoad($entity);
                yield $this->typed($entity);
            }
            $this->identityMap->assertCurrent($generation);
            if ($rlsRequired) {
                $this->tenantFactory->commitStreamTransaction();
            }
            $committed = true;
        } finally {
            // Fires on normal exhaustion (no-op — already committed), on exception,
            // AND when the generator is abandoned before exhaustion (caller breaks early).
            // The no-op rollback guard inside rollBackStreamTransaction() makes this safe
            // to call even when no transaction was opened (non-RLS entities).
            if ($rlsRequired && !$committed && $generation === $this->identityMap->generation) {
                $this->tenantFactory->rollBackStreamTransaction();
            }
        }
    }

    /**
     * The specification query's rows as $dtoClass instances — no UoW tracking.
     * A constructor parameter takes the column of its name or of its snake_case
     * name, as the database gives it. It keeps its default when it has no
     * column, or when the column is NULL and its type takes none. In a class
     * whose constructor has no parameters, only a property named exactly like
     * the column is filled.
     *
     * Fills the gap left by Doctrine 3's removal of partial objects.
     * Use this when you want entity-table columns but need a lighter DTO shape.
     *
     * @template D of object
     * @param  class-string<D>    $dtoClass
     * @param  Specification|null $specification
     * @return list<D>
     */
    public function findAllAs(string $dtoClass, ?Specification $specification = null): array
    {
        $frag = $this->buildQuery($specification)->build();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag, $dtoClass): array {
                $rows = $conn->fetchAll($frag->sql, $frag->bindings);
                return array_map(static fn(array $row): object => self::dtoFrom($dtoClass, $row), $rows);
            },
        );
    }

    /**
     * Returns only soft-deleted entities.
     *
     * Applies all pluggable scopes (via ScopeRegistry) in addition to the
     * NOT NULL filter — consistent with findAll() behaviour.
     *
     * @param Specification|null $specification
     * @return list<T>
     */
    public function onlyTrashed(?Specification $specification = null): array
    {
        $softCol = $this->classMetadata->softDeleteColumn;
        if ($softCol === null) {
            return [];
        }

        // Build via the standard path so ScopeRegistry fragments are applied,
        // then override the soft-delete condition with NOT NULL.
        $qb = new QueryBuilder($this->classMetadata);

        // NOT NULL on the soft-delete column (the inverse of the normal IS NULL filter)
        $qb = $qb->whereNotNull($softCol);

        // Tenant isolation, and a subclass's rows
        foreach ([$this->tenantFragment(), $this->discriminatorFragment()] as $fragment) {
            if ($fragment !== null) {
                $qb = $qb->withSpecification(new RawFragmentSpecification($fragment));
            }
        }

        // Pluggable scopes — same registry path as buildQuery(), without SoftDeleteScope
        foreach ($this->activeScopes()->fragmentsFor($this->classMetadata->class) as $scopeFrag) {
            $qb = $qb->withSpecification(new RawFragmentSpecification($scopeFrag));
        }

        if ($specification !== null) {
            $qb = $this->withCallerSpecification($qb, $specification);
        }

        $frag = $qb->build();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): array {
                $rows = $conn->fetchAll($frag->sql, $frag->bindings);
                return array_map($this->typed(...), $this->hydrateRows($rows));
            },
        );
    }

    // ── Protected escape hatch ───────────────────────────────────────────

    /**
     * Executes a raw SELECT and returns hydrated entities.
     *
     * @param array<string, mixed> $bindings
     * @return list<T>
     */
    protected function query(string $sql, array $bindings = []): array
    {
        if ($this->classMetadata->rlsEnabled) {
            throw TenantBoundaryException::rawSqlOnScopedTable();
        }
        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($sql, $bindings): array {
                $rows = $conn->fetchAll($sql, $bindings);
                return array_map($this->typed(...), $this->hydrateRows($rows));
            },
        );
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * The tenant predicate, on every driver, for tenant-scoped entities
     * (#[Entity(rlsEnabled: true)]): on PostgreSQL row-level security is a
     * second barrier. Null for a global entity, whose table has no tenant
     * column and must stay readable while a tenant is active. A tenant-scoped
     * entity without an active tenant is refused (TenancyException).
     */
    private function tenantFragment(): ?SqlFragment
    {
        if (!$this->classMetadata->rlsEnabled) {
            return null;
        }
        $this->identityMap->bindContext($this->tenantFactory->context);
        $tenant = $this->identityMap->requireTenant();

        return SqlFragment::of('tenant_id = :__tenant_id', ['__tenant_id' => $tenant]);
    }

    /** A class of a single-table hierarchy selects the rows of its own and its subclasses' discriminator values. */
    private function discriminatorFragment(): ?SqlFragment
    {
        return $this->classMetadata->discriminatorCondition();
    }

    private function buildQuery(?Specification $specification): QueryBuilder
    {
        $qb = new QueryBuilder($this->classMetadata);

        // Automatic soft-delete filter — applied unless withTrashed() was called
        $softCol = $this->classMetadata->softDeleteColumn;
        if ($softCol !== null && !$this->includeTrashed) {
            $qb = $qb->whereNull($softCol);
        }

        // Tenant isolation on every driver, and a subclass's rows
        foreach ([$this->tenantFragment(), $this->discriminatorFragment()] as $fragment) {
            if ($fragment !== null) {
                $qb = $qb->withSpecification(new RawFragmentSpecification($fragment));
            }
        }

        // Pluggable global scopes (ADR-009)
        foreach ($this->activeScopes()->fragmentsFor($this->classMetadata->class) as $scopeFrag) {
            $qb = $qb->withSpecification(new RawFragmentSpecification($scopeFrag));
        }

        if ($specification !== null) {
            $qb = $this->withCallerSpecification($qb, $specification);
        }

        return $qb;
    }

    /**
     * The registry without the scopes withoutScope() suppressed.
     */
    private function activeScopes(): ScopeRegistry
    {
        $registry = $this->scopeRegistry;
        foreach ($this->suppressedScopes as $scopeClass) {
            $registry = $registry->withoutScope($scopeClass);
        }

        return $registry;
    }

    /**
     * The entity as T, or null when it is of another class of its
     * single-table hierarchy: the row of that id is not this class's, as
     * Doctrine's find() answers.
     *
     * @return T|null
     */
    private function ofEntityClass(Entity $entity): ?Entity
    {
        $class = $this->entityClass();

        return $entity instanceof $class ? $entity : null;
    }

    /**
     * Narrows an entity of this repository's class to T. The IdentityMap and the
     * hydrator only hold entities of the mapped class, so the check never fails
     * for a repository built by RepositoryFactory.
     *
     * @return T
     */
    private function typed(Entity $entity): Entity
    {
        $class = $this->entityClass();
        if (!$entity instanceof $class) {
            throw InvalidRepositoryClassException::named(static::class);
        }

        return $entity;
    }

    /**
     * A DTO built from a row: through its constructor's parameters or, without
     * one, by property assignment.
     *
     * @template D of object
     * @param class-string<D>      $dtoClass
     * @param array<string, mixed> $row
     * @return D
     */
    private static function dtoFrom(string $dtoClass, array $row): object
    {
        $ref    = new \ReflectionClass($dtoClass);
        $params = $ref->getConstructor()?->getParameters() ?? [];

        // Named-argument constructor hydration
        if ($params !== []) {
            return $ref->newInstanceArgs(array_map(
                static function (\ReflectionParameter $param) use ($row): mixed {
                    $column = self::columnOf($param->getName(), $row);

                    return match (true) {
                        $column !== null && ($row[$column] !== null || $param->allowsNull()) => $row[$column],
                        $param->isDefaultValueAvailable() => $param->getDefaultValue(),
                        default => null,
                    };
                },
                $params,
            ));
        }

        // Fallback: property assignment
        $dto = $ref->newInstanceWithoutConstructor();
        foreach (array_keys($row) as $column) {
            if ($ref->hasProperty($column)) {
                $ref->getProperty($column)->setValue($dto, $row[$column]);
            }
        }

        return $dto;
    }

    /**
     * The row's column of a constructor parameter: its name, or its name in snake_case.
     *
     * @param array<string, mixed> $row
     */
    private static function columnOf(string $parameter, array $row): ?string
    {
        $snakeCase = strtolower((string) preg_replace(pattern: '/[A-Z]/', replacement: '_$0', subject: lcfirst($parameter)));

        return match (true) {
            array_key_exists($parameter, $row) => $parameter,
            array_key_exists($snakeCase, $row) => $snakeCase,
            default                            => null,
        };
    }

    /** Whether the IdentityMap already holds an entity of this class under the identity. */
    private function isKnown(mixed $identity): bool
    {
        return $identity !== null && $this->identityMap->has($this->classMetadata->identityClass(), $identity);
    }

    /** @param array<string, mixed> $row */
    private function hydrateRow(array $row): Entity
    {
        return $this->hydrateRows([$row])[0];
    }

    /**
     * The entities of the rows, in order, with postLoad run once all of them
     * are hydrated and only for those not already in the IdentityMap: like
     * Doctrine, the event waits for the whole result.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<Entity>
     */
    private function hydrateRows(array $rows): array
    {
        $entities = [];
        $loaded   = [];
        foreach ($rows as $row) {
            [$entity, $fresh] = $this->trackRow($row, $this->classMetadata->extractIdentity($row));
            $entities[]       = $entity;
            if ($fresh) {
                $loaded[] = $entity;
            }
        }

        // The fetch of their relations first (eager loaded, lazy wired), then postLoad
        $this->relationLoader->attachRelations($loaded);
        foreach ($loaded as $entity) {
            $this->unitOfWork->postLoad($entity);
        }

        return $entities;
    }

    /**
     * The entity the IdentityMap holds for the identity, or the row hydrated,
     * stored under it and tracked by the UnitOfWork; true when it was
     * hydrated here.
     *
     * @param array<string, mixed> $row
     * @return array{Entity, bool}
     */
    private function trackRow(array $row, mixed $idVal): array
    {
        $cached = $idVal !== null ? $this->identityMap->get($this->classMetadata->identityClass(), $idVal) : null;
        if ($cached !== null) {
            // A ghost of this row is filled from it, and counts as loaded here
            return [$cached, $this->relationLoader->fillGhost($cached, $row)];
        }

        // A single-table hierarchy's row is hydrated as the class its discriminator names
        $meta     = $this->metadata->forRow($this->classMetadata, $row);
        $entity   = $this->hydrator->hydrate($meta, $row);
        $snapshot = $this->hydrator->extract($meta, $entity);

        if ($idVal !== null) {
            $this->identityMap->store(class: $this->classMetadata->identityClass(), id: $idVal, entity: $entity);
        }

        $this->unitOfWork->trackManaged($entity, $snapshot);

        return [$entity, true];
    }

    /**
     * Adds the caller's specification after the soft-delete, tenant,
     * discriminator and scope predicates. A leading OR would join it as a
     * branch beside them and return rows they exclude, so it is refused on
     * every table (ADR-024).
     */
    private function withCallerSpecification(QueryBuilder $qb, Specification $specification): QueryBuilder
    {
        $fragment = $specification->toSqlFragment();
        if (preg_match('/^\s*OR\b/i', $fragment->sql) === 1) {
            throw UnsafeQueryException::specificationWidensScope();
        }

        return $qb->withSpecification(new RawFragmentSpecification($fragment));
    }
}

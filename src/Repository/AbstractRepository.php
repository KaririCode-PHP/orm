<?php

declare(strict_types=1);

namespace KaririCode\ORM\Repository;

use KaririCode\ORM\Connection\TenantConnectionFactory;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Repository;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Exception\EntityNotFoundException;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Exception\QueryDefinitionException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Pagination\CursorPage;
use KaririCode\ORM\Query\OrderBy;
use KaririCode\ORM\Query\QueryBuilder;
use KaririCode\ORM\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Query\SqlFragment;
use KaririCode\ORM\Relation\RelationLoader;
use KaririCode\ORM\UnitOfWork\UnitOfWork;

// ── AbstractRepository ───────────────────────────────────────────────

/**
 * Base repository providing full CRUD, Specification queries, cursor
 * pagination, and relation loading against a single entity class.
 *
 * V4.1 additions:
 *  - Soft-delete filter: WHERE deleted_at IS NULL appended automatically
 *    on every SELECT for #[SoftDeletable] entities.
 *  - withRelations(): batch-loads named relations via RelationLoader
 *    (single SELECT per relation — no N+1).
 *  - withTrashed(): overrides soft-delete filter to include deleted rows.
 *
 * Concrete repositories extend this and add domain-specific finders:
 *
 *   final class NotificationRepository extends AbstractRepository
 *   {
 *       protected function entityClass(): string { return Notification::class; }
 *
 *       public function findPending(): array
 *       {
 *           return $this->findAll(new PendingStatus());
 *       }
 *   }
 *
 * @template T of Entity
 * @implements Repository<T>
 */
abstract class AbstractRepository implements Repository
{
    private readonly ClassMetadata $classMetadata;
    private bool $includeTrashed = false;
    /** @var list<class-string> */
    private array $suppressedScopes = [];

    // Kept for constructor compatibility (see parameter comment below)
    // @phpstan-ignore constructor.unusedParameter
    public function __construct(
        // Unused since 4.6.0 (queries go through TenantConnectionFactory); kept for
        // constructor compatibility, removal scheduled for the next major.
        DatabaseConnection              $connection,
        private readonly TenantConnectionFactory $tenantFactory,
        private readonly MetadataRegistry        $metadata,
        private readonly ReadonlyHydrator        $hydrator,
        private readonly IdentityMap             $identityMap,
        private readonly UnitOfWork              $unitOfWork,
        private readonly RelationLoader          $relationLoader,
        private readonly ScopeRegistry           $scopeRegistry = new ScopeRegistry(),
    ) {
        $this->classMetadata = $metadata->get($this->entityClass());
    }

    // ── Abstract ─────────────────────────────────────────────────────────

    /** @return class-string<T> */
    abstract protected function entityClass(): string;

    // ── Repository ───────────────────────────────────────────────────────

    public function find(mixed $id): ?Entity
    {
        if ($this->identityMap->has($this->classMetadata->class, $id)) {
            $cached = $this->identityMap->get($this->classMetadata->class, $id);

            // If soft-delete is active and we're not including trashed rows, verify
            // the cached entity hasn't been soft-deleted in this request cycle.
            // executeSoftDelete stamps the deleted_at property in-memory after flush —
            // returning a deleted entity from cache would violate caller expectations.
            if ($this->classMetadata->isSoftDeletable()
                && !$this->includeTrashed
                && $cached !== null
            ) {
                $softCol  = $this->classMetadata->softDeleteColumn;
                $propName = $this->classMetadata->propertyForColumn($softCol);
                $ref      = new \ReflectionClass($cached);
                $deletedAt = ($propName !== null && $ref->hasProperty($propName))
                    ? $ref->getProperty($propName)->getValue($cached)
                    : null;

                if ($deletedAt !== null) {
                    // Entity was soft-deleted in this cycle — treat as not found
                    $this->identityMap->remove($this->classMetadata->class, $id);
                    return null;
                }
            }

            return $cached;
        }

        // Build WHERE clause for single or composite PK
        $whereParts   = [];
        $findBindings = [];

        if ($this->classMetadata->isCompositePk()) {
            // $id must be an associative array: ['col1' => val1, 'col2' => val2]
            if (!is_array($id)) {
                throw QueryDefinitionException::invalidCompositeId($this->classMetadata->class);
            }
            foreach ($this->classMetadata->compositeIdColumns as $pkCol) {
                $param                  = "pk_{$pkCol->columnName}";
                $findBindings[$param]   = $id[$pkCol->columnName]
                    ?? $id[$pkCol->propertyName]
                    ?? throw QueryDefinitionException::invalidCompositeId($this->classMetadata->class);
                $whereParts[] = "{$pkCol->columnName} = :{$param}";
            }
        } else {
            $idCol                  = $this->classMetadata->idColumn->columnName;
            $findBindings['pk_id']  = $id;
            $whereParts[]           = "{$idCol} = :pk_id";
        }

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s',
            $this->classMetadata->qualifiedTable(),
            implode(' AND ', $whereParts),
        );

        if ($this->classMetadata->isSoftDeletable() && !$this->includeTrashed) {
            $sql .= " AND {$this->classMetadata->softDeleteColumn} IS NULL";
        }

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($sql, $findBindings): ?Entity {
                $row = $conn->fetchOne($sql, $findBindings);
                return $row !== null ? $this->hydrateAndTrack($row) : null;
            },
        );
    }

    /** @deprecated 4.7.0 Use get(); removed in the next major. */
    public function findOrFail(mixed $id): Entity
    {
        return $this->get($id);
    }

    public function get(mixed $id): Entity
    {
        return $this->find($id)
            ?? throw EntityNotFoundException::byId($this->classMetadata->class, $id);
    }

    public function findAll(?Specification $specification = null): array
    {
        $frag = $this->buildQuery($specification)->build();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): array {
                $rows = $conn->fetchAll($frag->sql, $frag->bindings);
                return array_map(fn(array $row) => $this->hydrateAndTrack($row), $rows);
            },
        );
    }

    public function findOne(Specification $specification): ?Entity
    {
        $frag = $this->buildQuery($specification)->limit(1)->build();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): ?Entity {
                $row = $conn->fetchOne($frag->sql, $frag->bindings);
                return $row !== null ? $this->hydrateAndTrack($row) : null;
            },
        );
    }

    public function paginate(
        ?Specification $specification,
        int $limit,
        ?string $cursor = null,
    ): CursorPage {
        if ($this->classMetadata->isCompositePk()) {
            throw QueryDefinitionException::compositeKeyNotSupported('paginate', $this->classMetadata->class);
        }

        $qb = $this->buildQuery($specification)
            ->orderBy(OrderBy::asc($this->classMetadata->idColumn->columnName));

        if ($cursor !== null) {
            // The cursor is client-controlled. Only the primary-key column that the
            // server encoded may be read from it — accepting arbitrary keys would let
            // a client compare ANY column (even unexposed ones) through pagination.
            $cursorIdCol = $this->classMetadata->idColumn->columnName;
            $cursorData  = CursorPage::decodeCursor($cursor);
            if (array_keys($cursorData) !== [$cursorIdCol]) {
                throw InvalidCursorException::malformed();
            }
            $qb = $qb->andWhere($cursorIdCol, '>', $cursorData[$cursorIdCol]);
        }

        $frag  = $qb->limit($limit + 1)->build();
        $idCol = $this->classMetadata->idColumn->columnName;

        /** @var CursorPage<T> $page */
        $page = $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag, $limit, $idCol): CursorPage {
                $rows     = $conn->fetchAll($frag->sql, $frag->bindings);
                $entities = array_map(fn(array $row) => $this->hydrateAndTrack($row), $rows);

                return CursorPage::fromOverfetch(
                    items: $entities,
                    limit: $limit,
                    cursorExtractor: function (Entity $entity) use ($idCol): array {
                        $row = $this->hydrator->extract($this->classMetadata, $entity);
                        return [$idCol => $row[$idCol]];
                    },
                );
            },
        );

        return $page;
    }

    public function save(Entity $entity): void
    {
        $row   = $this->hydrator->extract($this->classMetadata, $entity);
        $idVal = $this->classMetadata->extractIdentity($row);

        if ($idVal !== null && $this->identityMap->has($this->classMetadata->class, $idVal)) {
            $this->unitOfWork->scheduleUpdate($entity);
        } else {
            $this->unitOfWork->scheduleInsert($entity);
        }
    }

    public function remove(Entity $entity): void
    {
        $this->unitOfWork->scheduleDelete($entity);
    }

    public function count(?Specification $specification = null): int
    {
        $frag = $this->buildQuery($specification)->buildCount();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): int {
                $row = $conn->fetchOne($frag->sql, $frag->bindings);
                return (int) ($row['cnt'] ?? 0);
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
     * Entities yielded from stream() are NOT tracked by UnitOfWork.
     * Use this for read-only iteration only — calling save() on a streamed
     * entity will schedule an INSERT, not an UPDATE (ADR-ORM-019 §4).
     *
     * RLS isolation: for #[Entity(rlsEnabled: true)] entities a transaction is
     * opened and the tenant parameter activated before the cursor is executed.
     * The transaction is committed when the generator is exhausted and rolled back
     * on exception. Consumers that break early must call Generator::throw() or
     * Generator::getReturn() to trigger cleanup (standard PHP generator protocol).
     *
     * @return \Generator<T>
     */
    public function stream(?Specification $specification = null): \Generator
    {
        $frag = $this->buildQuery($specification)->build();
        $rlsRequired = $this->classMetadata->rlsEnabled;

        $conn      = $this->tenantFactory->openStreamTransaction($rlsRequired);
        $committed = false;
        try {
            foreach ($conn->fetchGenerator($frag->sql, $frag->bindings) as $row) {
                yield $this->hydrator->hydrate($this->classMetadata, $row);
            }
            $this->tenantFactory->commitStreamTransaction();
            $committed = true;
        } finally {
            // Fires on normal exhaustion (no-op — already committed), on exception,
            // AND when the generator is abandoned before exhaustion (caller breaks early).
            // The no-op rollback guard inside rollBackStreamTransaction() makes this safe
            // to call even when no transaction was opened (non-RLS entities).
            if (!$committed) {
                $this->tenantFactory->rollBackStreamTransaction();
            }
        }
    }

    /**
     * Executes the specification query and hydrates results as $dtoClass instances
     * via constructor promotion / public property assignment — no UoW tracking.
     *
     * Fills the gap left by Doctrine 3's removal of partial objects.
     * Use this when you want entity-table columns but need a lighter DTO shape.
     *
     * @template D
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
                return array_map(static function (array $row) use ($dtoClass): mixed {
                    $ref = new \ReflectionClass($dtoClass);
                    // Named-argument constructor hydration
                    $params = $ref->getConstructor()?->getParameters() ?? [];
                    if ($params !== []) {
                        $args = [];
                        foreach ($params as $param) {
                            $col    = strtolower((string) preg_replace('/[A-Z]/', '_$0', lcfirst($param->getName())));
                            $args[] = $row[$param->getName()] ?? $row[$col] ?? null;
                        }
                        return $ref->newInstanceArgs($args);
                    }
                    // Fallback: public property assignment
                    $dto = $ref->newInstanceWithoutConstructor();
                    foreach ($row as $col => $val) {
                        if ($ref->hasProperty($col)) {
                            $ref->getProperty($col)->setValue($dto, $val);
                        }
                    }
                    return $dto;
                }, $rows);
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
        if (!$this->classMetadata->isSoftDeletable()) {
            return [];
        }

        // Build via the standard path so ScopeRegistry fragments are applied,
        // then override the soft-delete condition with NOT NULL.
        $qb = new QueryBuilder($this->classMetadata);

        // NOT NULL on the soft-delete column (the inverse of the normal IS NULL filter)
        $qb = $qb->whereNotNull($this->classMetadata->softDeleteColumn);

        // Tenant isolation
        $tenantFrag = $this->tenantFactory->tenantWhereFragment();
        if ($tenantFrag !== null) {
            $qb = $qb->withSpecification(new \KaririCode\ORM\Specification\RawFragmentSpecification($tenantFrag));
        }

        // Pluggable scopes — same registry path as buildQuery(), without SoftDeleteScope
        $activeRegistry = $this->suppressedScopes !== []
            ? array_reduce(
                $this->suppressedScopes,
                static fn(ScopeRegistry $r, string $cls) => $r->withoutScope($cls),
                $this->scopeRegistry,
              )
            : $this->scopeRegistry;

        foreach ($activeRegistry->fragmentsFor($this->classMetadata->class) as $scopeFrag) {
            $qb = $qb->withSpecification(new \KaririCode\ORM\Specification\RawFragmentSpecification($scopeFrag));
        }

        if ($specification !== null) {
            $qb = $qb->withSpecification($specification);
        }

        $frag = $qb->build();

        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($frag): array {
                $rows = $conn->fetchAll($frag->sql, $frag->bindings);
                return array_map(fn(array $row) => $this->hydrateAndTrack($row), $rows);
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
        return $this->tenantFactory->withTenantTransaction(
            rlsRequired: $this->classMetadata->rlsEnabled,
            operation: function (DatabaseConnection $conn) use ($sql, $bindings): array {
                $rows = $conn->fetchAll($sql, $bindings);
                return array_map(fn(array $row) => $this->hydrateAndTrack($row), $rows);
            },
        );
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function buildQuery(?Specification $specification): QueryBuilder
    {
        $qb = new QueryBuilder($this->classMetadata);

        // Automatic soft-delete filter — applied unless withTrashed() was called
        if ($this->classMetadata->isSoftDeletable() && !$this->includeTrashed) {
            $qb = $qb->whereNull($this->classMetadata->softDeleteColumn);
        }

        // WHERE-based tenant isolation for non-RLS databases (MySQL, SQLite).
        // PostgreSQL strategy returns null here — RLS enforces isolation server-side.
        $tenantFrag = $this->tenantFactory->tenantWhereFragment();
        if ($tenantFrag !== null) {
            $qb = $qb->withSpecification(new \KaririCode\ORM\Specification\RawFragmentSpecification($tenantFrag));
        }

        // Pluggable global scopes (ADR-ORM-015)
        $activeRegistry = $this->suppressedScopes !== []
            ? array_reduce(
                $this->suppressedScopes,
                static fn(ScopeRegistry $r, string $cls) => $r->withoutScope($cls),
                $this->scopeRegistry,
              )
            : $this->scopeRegistry;

        foreach ($activeRegistry->fragmentsFor($this->classMetadata->class) as $scopeFrag) {
            $qb = $qb->withSpecification(new \KaririCode\ORM\Specification\RawFragmentSpecification($scopeFrag));
        }

        if ($specification !== null) {
            $qb = $qb->withSpecification($specification);
        }

        return $qb;
    }

    private function hydrateAndTrack(array $row): Entity
    {
        $idVal = $this->classMetadata->extractIdentity($row);

        if ($idVal !== null && $this->identityMap->has($this->classMetadata->class, $idVal)) {
            return $this->identityMap->get($this->classMetadata->class, $idVal);
        }

        $entity   = $this->hydrator->hydrate($this->classMetadata, $row);
        $snapshot = $this->hydrator->extract($this->classMetadata, $entity);

        if ($idVal !== null) {
            $this->identityMap->store($this->classMetadata->class, $idVal, $entity);
        }

        $this->unitOfWork->trackManaged($entity, $snapshot);

        return $entity;
    }
}

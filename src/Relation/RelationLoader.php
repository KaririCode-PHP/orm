<?php

declare(strict_types=1);

namespace KaririCode\ORM\Relation;

use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\UnitOfWork;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Mapping\RelationMetadata;

// ── RelationLoader ───────────────────────────────────────────────────

/**
 * Loads relations: batched eager loading for many parents, or a lazy ghost
 * for one related entity.
 *
 * loadEager() collects the keys of all parents, issues one SELECT … IN per
 * relation (a pivot JOIN for many_to_many) and assigns the results, so no
 * relation costs N+1 queries. loadLazy() returns a PHP 8.4 lazy ghost whose
 * first property access selects the row. Rows already in the IdentityMap
 * are reused; new ones are stored there and, on a loader from
 * withUnitOfWork(), tracked by the unit of work, so changes to related
 * entities are flushed, and given their postLoad. Accepted
 * types: has_one, has_many, belongs_to, many_to_many and the camelCase
 * aliases.
 *
 * Preconditions: relation names exist on the parent class
 * (MappingException 5207). Relation queries carry no tenant predicate or
 * soft-delete filter. A lazy ghost whose row is missing keeps its
 * properties uninitialized.
 *
 * Thread-safety: request-scoped through the IdentityMap and unit of work.
 *
 * Side effects: database reads; writes relation properties of the parents.
 *
 * Example: `$loader->loadEager(parents: $posts, relationName: 'comments');`
 *
 * References: ADR-005; SPEC-001 §8.
 */
final class RelationLoader
{
    /** Tracks the entities this loader hydrates; see withUnitOfWork(). */
    private ?UnitOfWork $unitOfWork = null;

    /** @var list<Entity> entities loadEager() hydrated, whose postLoad waits for the whole load */
    private array $loaded = [];

    public function __construct(
        private readonly MetadataRegistry $metadata,
        private readonly ReadonlyHydrator $hydrator,
        private readonly IdentityMap      $identityMap,
        private readonly DatabaseConnection       $connection,
    ) {}

    /**
     * A copy whose loaded entities the unit of work tracks, so a change to a
     * related entity is flushed like one to an entity a repository loaded.
     * Without it they sit in the IdentityMap unmanaged.
     */
    public function withUnitOfWork(UnitOfWork $unitOfWork): self
    {
        $clone             = clone $this;
        $clone->unitOfWork = $unitOfWork;

        return $clone;
    }

    // ── Public API ───────────────────────────────────────────────────────

    /**
     * Eager-loads a relation for a batch of parent entities.
     *
     * Issues a single SELECT WHERE fk IN (...) for all parents,
     * then sets the relation property on each parent accordingly.
     *
     * @param list<Entity> $parents
     */
    public function loadEager(array $parents, string $relationName): void
    {
        if ($parents === []) {
            return;
        }

        $parentMeta = $this->metadata->get($parents[0]::class);
        $relMeta    = $this->findRelationMeta($parentMeta, $relationName);

        try {
            match ($relMeta->type) {
                Relation::HAS_ONE, 'hasOne'             => $this->loadHasOne(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
                Relation::HAS_MANY, 'hasMany'           => $this->loadHasMany(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
                Relation::BELONGS_TO, 'belongsTo'       => $this->loadBelongsTo(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
                Relation::MANY_TO_MANY, 'belongsToMany' => $this->loadBelongsToMany(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
                default                                 => throw MappingException::unsupportedRelationType($relMeta->type),
            };
        } finally {
            $loaded       = $this->loaded;
            $this->loaded = [];
        }

        // Once every related entity is hydrated and assigned, as Doctrine defers postLoad
        foreach ($loaded as $entity) {
            $this->unitOfWork?->postLoad($entity);
        }
    }

    /**
     * Returns a PHP 8.4 lazy ghost for the related entity.
     * The actual SELECT is deferred until first property access.
     *
     * @param class-string<Entity> $targetClass
     */
    public function loadLazy(string $targetClass, mixed $foreignKeyValue): Entity
    {
        // Return from IdentityMap if already loaded
        $known = $this->identityMap->get($targetClass, $foreignKeyValue);
        if ($known !== null) {
            return $known;
        }

        $targetMeta = $this->metadata->get($targetClass);
        $idCol      = $targetMeta->idColumn->columnName;
        $connection = $this->connection;
        $hydrator   = $this->hydrator;
        $identityMap = $this->identityMap;
        $unitOfWork  = $this->unitOfWork;

        $ref = new \ReflectionClass($targetClass);

        // PHP 8.4 lazy ghost — initializer fires on first property access
        return $ref->newLazyGhost(
            function (Entity $ghost) use ($targetMeta, $idCol, $foreignKeyValue, $connection, $hydrator, $identityMap, $unitOfWork): void {
                $sql = "SELECT * FROM {$targetMeta->qualifiedTable()} WHERE {$idCol} = :id";
                $row = $connection->fetchOne($sql, ['id' => $foreignKeyValue]);

                if ($row === null) {
                    return; // ghost stays uninitialised
                }

                // Hydrate via the type-converting hydrator — same code path as
                // eager loading. Direct setValue() is prohibited here because it
                // bypasses TypeConverter (DateTimeImmutable, UUID, enum, etc.)
                $hydrated = $hydrator->hydrate($targetMeta, $row);

                // Copy all mapped properties from the freshly-hydrated entity
                // into the ghost object, which was already partially initialised.
                $hydratedRef = new \ReflectionClass($targetMeta->class);
                $idPropName  = $targetMeta->idColumn->propertyName;
                $allProps    = array_merge([$targetMeta->idColumn], $targetMeta->columns);

                foreach ($allProps as $colMeta) {
                    $prop = $hydratedRef->getProperty($colMeta->propertyName);
                    $prop->setValue($ghost, $prop->getValue($hydrated));
                }

                foreach ($targetMeta->embedded as $emb) {
                    $prop = $hydratedRef->getProperty($emb->propertyName);
                    $prop->setValue($ghost, $prop->getValue($hydrated));
                }

                $identityMap->store(class: $targetMeta->class, id: $foreignKeyValue, entity: $ghost);
                $unitOfWork?->trackManaged($ghost, $hydrator->extract($targetMeta, $ghost));
                $unitOfWork?->postLoad($ghost);
            },
        );
    }

    // ── Eager load strategies ────────────────────────────────────────────

    /**
     * @param list<Entity> $parents
     */
    private function loadHasOne(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): void {
        $parentIds = $this->extractParentIds($parents, $parentMeta);

        if ($parentIds === []) {
            return;
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $fkCol      = $relMeta->foreignKey;

        $rows = $this->fetchByKeys(table: $targetMeta->qualifiedTable(), keyCol: $fkCol, keyValues: $parentIds);

        // Index related entities by FK value for O(1) distribution
        $indexed = [];
        foreach ($rows as $row) {
            $entity = $this->hydrateRelated($targetMeta, $row);
            $indexed[self::keyOf($row[$fkCol] ?? null)] = $entity;
        }

        // Distribute to parents
        foreach ($parents as $parent) {
            $related = $indexed[self::keyOf($this->extractId($parent, $parentMeta))] ?? null;
            $this->setRelationProperty(entity: $parent, property: $relMeta->propertyName, value: $related);
        }
    }

    /**
     * @param list<Entity> $parents
     */
    private function loadHasMany(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): void {
        $parentIds = $this->extractParentIds($parents, $parentMeta);

        if ($parentIds === []) {
            return;
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $fkCol      = $relMeta->foreignKey;

        $rows = $this->fetchByKeys(table: $targetMeta->qualifiedTable(), keyCol: $fkCol, keyValues: $parentIds);

        // Group related entities by FK value
        $indexed = [];
        foreach ($rows as $row) {
            $entity = $this->hydrateRelated($targetMeta, $row);
            $indexed[self::keyOf($row[$fkCol] ?? null)][] = $entity;
        }

        // Distribute to parents
        foreach ($parents as $parent) {
            $this->setRelationProperty(
                entity: $parent,
                property: $relMeta->propertyName,
                value: $indexed[self::keyOf($this->extractId($parent, $parentMeta))] ?? [],
            );
        }
    }

    /**
     * @param list<Entity> $parents
     */
    private function loadBelongsTo(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): void {
        $fkValues = $this->collectForeignKeys($parents, $relMeta);

        if ($fkValues === []) {
            return;
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $ownerKey   = $relMeta->ownerKey !== '' ? $relMeta->ownerKey : $targetMeta->idColumn->columnName;
        $rows       = $this->fetchByKeys(table: $targetMeta->qualifiedTable(), keyCol: $ownerKey, keyValues: array_values($fkValues));

        // Index by owner key
        $indexed = [];
        foreach ($rows as $row) {
            $entity = $this->hydrateRelated($targetMeta, $row);
            $indexed[self::keyOf($row[$ownerKey] ?? null)] = $entity;
        }

        // Distribute to parents
        foreach ($parents as $parent) {
            $fkPropName = $this->foreignKeyProperty($parent, $relMeta);
            $ref        = new \ReflectionClass($parent);
            if (!$ref->hasProperty($fkPropName)) {
                continue;
            }
            $this->setRelationProperty(
                entity: $parent,
                property: $relMeta->propertyName,
                value: self::relatedFor($indexed, $ref->getProperty($fkPropName)->getValue($parent)),
            );
        }
    }

    /**
     * The distinct, non-null foreign-key values of the parents, keyed by
     * keyOf() so equal values are fetched once.
     *
     * @param list<Entity> $parents
     * @return array<int|string, mixed>
     */
    private function collectForeignKeys(array $parents, RelationMetadata $relMeta): array
    {
        // Parents without the property give null, like parents whose foreign key is unset.
        $values = array_filter(
            array_map(fn(Entity $parent): mixed => $this->foreignKeyValue($parent, $relMeta), $parents),
            static fn(mixed $value): bool => $value !== null,
        );

        return array_combine(array_map(self::keyOf(...), $values), $values);
    }

    /** The parent's foreign-key value, or null when the property is missing or unset. */
    private function foreignKeyValue(Entity $parent, RelationMetadata $relMeta): mixed
    {
        $fkPropName = $this->foreignKeyProperty($parent, $relMeta);
        $ref        = new \ReflectionClass($parent);

        return $ref->hasProperty($fkPropName) ? $ref->getProperty($fkPropName)->getValue($parent) : null;
    }

    /**
     * The related entity indexed under a foreign-key value; none for null.
     *
     * @param array<int|string, Entity> $indexed
     */
    private static function relatedFor(array $indexed, mixed $fkVal): ?Entity
    {
        return $fkVal === null ? null : ($indexed[self::keyOf($fkVal)] ?? null);
    }

    /**
     * The parent property holding the relation's foreign key: the ClassMetadata
     * reverse lookup respects explicit #[Column] name mappings; raw FK columns
     * that are not mapped fall back to the snake_case → camelCase convention.
     */
    private function foreignKeyProperty(Entity $parent, RelationMetadata $relMeta): string
    {
        return $this->metadata->get($parent::class)->propertyForColumn($relMeta->foreignKey)
            ?? self::columnToProperty($relMeta->foreignKey);
    }

    /**
     * A value as an array key: a scalar as its string form (PHP turns a
     * numeric one back into an int key), anything else serialized — the same
     * value always gives the same key on the side that indexes and on the
     * side that looks up.
     */
    private static function keyOf(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : serialize($value);
    }

    /**
     * @param list<Entity> $parents
     */
    private function loadBelongsToMany(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): void {
        $parentIds = $this->extractParentIds($parents, $parentMeta);

        if ($parentIds === [] || $relMeta->pivotTable === null) {
            return;
        }

        $targetMeta      = $this->metadata->get($relMeta->targetEntity);
        $pivotTable      = $relMeta->pivotTable;
        $pivotForeignKey = $relMeta->pivotForeignKey ?? $relMeta->foreignKey;
        $pivotRelatedKey = $relMeta->pivotRelatedKey ?? $targetMeta->idColumn->columnName;
        $targetTable     = $targetMeta->qualifiedTable();
        $targetIdCol     = $targetMeta->idColumn->columnName;

        // Single JOIN query: pivot JOIN target
        $placeholders = implode(', ', array_map(
            static fn(int $i) => ":pid_{$i}",
            array_keys($parentIds),
        ));
        $bindings = array_combine(array_map(static fn(int $i): string => "pid_{$i}", array_keys($parentIds)), $parentIds);

        $sql = "SELECT p.{$pivotForeignKey} AS __pivot_parent_id, t.*
                FROM {$pivotTable} p
                INNER JOIN {$targetTable} t ON t.{$targetIdCol} = p.{$pivotRelatedKey}
                WHERE p.{$pivotForeignKey} IN ({$placeholders})";

        $rows = $this->connection->fetchAll($sql, $bindings);

        // Group by parent id
        $indexed = [];
        foreach ($rows as $row) {
            $parentKey = self::keyOf($row['__pivot_parent_id'] ?? null);
            unset($row['__pivot_parent_id']);
            $indexed[$parentKey][] = $this->hydrateRelated($targetMeta, $row);
        }

        foreach ($parents as $parent) {
            $this->setRelationProperty(
                entity: $parent,
                property: $relMeta->propertyName,
                value: $indexed[self::keyOf($this->extractId($parent, $parentMeta))] ?? [],
            );
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function findRelationMeta(ClassMetadata $meta, string $name): RelationMetadata
    {
        foreach ($meta->relations as $rel) {
            if ($rel->propertyName === $name) {
                return $rel;
            }
        }
        throw MappingException::unknownRelation($meta->class, $name);
    }

    /**
     * @param list<Entity> $parents
     * @return list<mixed>
     */
    private function extractParentIds(array $parents, ClassMetadata $meta): array
    {
        return array_map(fn(Entity $parent): mixed => $this->extractId($parent, $meta), $parents);
    }

    private function extractId(Entity $entity, ClassMetadata $meta): mixed
    {
        if ($meta->isCompositePk()) {
            // Composite-PK entities cannot serve as relation parents in V4.x —
            // IN () batching requires a scalar key; composite FKs need multi-column IN.
            throw MappingException::unsupportedRelationType(
                'composite-PK parent in ' . $meta->class,
            );
        }
        $ref = new \ReflectionClass($entity);
        return $ref->getProperty($meta->idColumn->propertyName)->getValue($entity);
    }

    /**
     * @param list<mixed> $keyValues
     * @return list<array<string, mixed>>
     */
    private function fetchByKeys(string $table, string $keyCol, array $keyValues): array
    {
        $placeholders = implode(', ', array_map(
            static fn(int $i) => ":k_{$i}",
            array_keys($keyValues),
        ));
        $bindings = array_combine(array_map(static fn(int $i): string => "k_{$i}", array_keys($keyValues)), $keyValues);

        $sql = "SELECT * FROM {$table} WHERE {$keyCol} IN ({$placeholders})";
        return $this->connection->fetchAll($sql, $bindings);
    }

    /** @param array<string, mixed> $row */
    private function hydrateRelated(ClassMetadata $meta, array $row): Entity
    {
        return $this->trackRelated(meta: $meta, row: $row, idVal: $meta->extractIdentity($row));
    }

    /**
     * The entity the IdentityMap already holds for the id, or the row hydrated
     * and stored under it.
     *
     * @param array<string, mixed> $row
     */
    private function trackRelated(ClassMetadata $meta, array $row, mixed $idVal): Entity
    {
        $known = $idVal !== null ? $this->identityMap->get($meta->class, $idVal) : null;

        if ($known !== null) {
            return $known;
        }

        $entity = $this->hydrator->hydrate($meta, $row);

        if ($idVal !== null) {
            $this->identityMap->store(class: $meta->class, id: $idVal, entity: $entity);
        }

        $this->unitOfWork?->trackManaged($entity, $this->hydrator->extract($meta, $entity));
        $this->loaded[] = $entity;

        return $entity;
    }

    private function setRelationProperty(Entity $entity, string $property, mixed $value): void
    {
        $ref = new \ReflectionClass($entity);
        if ($ref->hasProperty($property)) {
            $ref->getProperty($property)->setValue($entity, $value);
        }
    }

    private static function columnToProperty(string $column): string
    {
        return lcfirst(str_replace(search: '_', replace: '', subject: ucwords($column, '_')));
    }
}

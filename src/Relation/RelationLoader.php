<?php

declare(strict_types=1);

namespace KaririCode\ORM\Relation;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Identity\IdentityMap;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Mapping\RelationMetadata;

// ── RelationLoader ───────────────────────────────────────────────────

/**
 * Loads entity relations via batch eager loading or PHP 8.4 lazy ghosts.
 *
 * EAGER (default): All FKs from the parent entities are collected, a single
 *   SELECT WHERE fk IN (...) is issued, and results are distributed back to
 *   parents. This completely prevents N+1 for known access patterns.
 *
 * LAZY (PHP 8.4): A ghost object is returned that initialises itself on first
 *   property access via ReflectionClass::newLazyGhost(). No DB round-trip
 *   until properties are actually read.
 *
 * Supports relation types: hasOne, hasMany, belongsTo, belongsToMany.
 *
 * ADR-ORM-012: RelationLoader always uses the IdentityMap — if the related
 * entity is already loaded it is returned without a DB round-trip.
 */
final class RelationLoader
{
    public function __construct(
        private readonly MetadataRegistry $metadata,
        private readonly ReadonlyHydrator $hydrator,
        private readonly IdentityMap      $identityMap,
        private readonly DatabaseConnection       $connection,
    ) {}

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

        match ($relMeta->type) {
            'hasOne'        => $this->loadHasOne($parents, $parentMeta, $relMeta),
            'hasMany'       => $this->loadHasMany($parents, $parentMeta, $relMeta),
            'belongsTo'     => $this->loadBelongsTo($parents, $parentMeta, $relMeta),
            'belongsToMany' => $this->loadBelongsToMany($parents, $parentMeta, $relMeta),
            default         => throw MappingException::unsupportedRelationType($relMeta->type),
        };
    }

    /**
     * Returns a PHP 8.4 lazy ghost for the related entity.
     * The actual SELECT is deferred until first property access.
     *
     * @param class-string $targetClass
     */
    public function loadLazy(string $targetClass, mixed $foreignKeyValue): object
    {
        // Return from IdentityMap if already loaded
        if ($this->identityMap->has($targetClass, $foreignKeyValue)) {
            return $this->identityMap->get($targetClass, $foreignKeyValue);
        }

        $targetMeta = $this->metadata->get($targetClass);
        $idCol      = $targetMeta->idColumn->columnName;
        $connection = $this->connection;
        $hydrator   = $this->hydrator;
        $identityMap = $this->identityMap;

        $ref = new \ReflectionClass($targetClass);

        // PHP 8.4 lazy ghost — initializer fires on first property access
        return $ref->newLazyGhost(
            function (object $ghost) use ($targetMeta, $idCol, $foreignKeyValue, $connection, $hydrator, $identityMap): void {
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

                $identityMap->store($targetMeta->class, $foreignKeyValue, $ghost);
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

        $rows = $this->fetchByKeys($targetMeta->qualifiedTable(), $fkCol, $parentIds);

        // Index related entities by FK value for O(1) distribution
        $indexed = [];
        foreach ($rows as $row) {
            $entity = $this->hydrateRelated($targetMeta, $row);
            $indexed[$row[$fkCol]] = $entity;
        }

        // Distribute to parents
        foreach ($parents as $parent) {
            $parentId = $this->extractId($parent, $parentMeta);
            $related  = $indexed[$parentId] ?? null;
            $this->setRelationProperty($parent, $relMeta->propertyName, $related);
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

        $rows = $this->fetchByKeys($targetMeta->qualifiedTable(), $fkCol, $parentIds);

        // Group related entities by FK value
        $indexed = [];
        foreach ($rows as $row) {
            $entity = $this->hydrateRelated($targetMeta, $row);
            $fkVal  = $row[$fkCol];
            $indexed[$fkVal][] = $entity;
        }

        // Distribute to parents
        foreach ($parents as $parent) {
            $parentId = $this->extractId($parent, $parentMeta);
            $this->setRelationProperty($parent, $relMeta->propertyName, $indexed[$parentId] ?? []);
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
        // Collect all FK values from parent entities
        $fkValues = [];
        foreach ($parents as $parent) {
            // Use ClassMetadata reverse lookup — respects explicit #[Column] name mappings.
            // Falls back to convention-based conversion only if not in metadata (raw FK columns).
            $parentMeta = $this->metadata->get($parent::class);
            $fkPropName = $parentMeta->propertyForColumn($relMeta->foreignKey)
                ?? self::columnToProperty($relMeta->foreignKey);
            $ref  = new \ReflectionClass($parent);
            if ($ref->hasProperty($fkPropName)) {
                $fkVal = $ref->getProperty($fkPropName)->getValue($parent);
                if ($fkVal !== null) {
                    $fkValues[$fkVal] = true;
                }
            }
        }

        if ($fkValues === []) {
            return;
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $ownerKey   = $relMeta->ownerKey ?: $targetMeta->idColumn->columnName;
        $rows       = $this->fetchByKeys($targetMeta->qualifiedTable(), $ownerKey, array_keys($fkValues));

        // Index by owner key
        $indexed = [];
        foreach ($rows as $row) {
            $entity             = $this->hydrateRelated($targetMeta, $row);
            $indexed[$row[$ownerKey]] = $entity;
        }

        // Distribute to parents
        foreach ($parents as $parent) {
            $parentMeta = $this->metadata->get($parent::class);
            $fkPropName = $parentMeta->propertyForColumn($relMeta->foreignKey)
                ?? self::columnToProperty($relMeta->foreignKey);
            $ref     = new \ReflectionClass($parent);
            if (!$ref->hasProperty($fkPropName)) {
                continue;
            }
            $fkVal   = $ref->getProperty($fkPropName)->getValue($parent);
            $related = ($fkVal !== null) ? ($indexed[$fkVal] ?? null) : null;
            $this->setRelationProperty($parent, $relMeta->propertyName, $related);
        }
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
        $bindings = [];
        foreach ($parentIds as $i => $id) {
            $bindings["pid_{$i}"] = $id;
        }

        $sql = "SELECT p.{$pivotForeignKey} AS __pivot_parent_id, t.*
                FROM {$pivotTable} p
                INNER JOIN {$targetTable} t ON t.{$targetIdCol} = p.{$pivotRelatedKey}
                WHERE p.{$pivotForeignKey} IN ({$placeholders})";

        $rows = $this->connection->fetchAll($sql, $bindings);

        // Group by parent id
        $indexed = [];
        foreach ($rows as $row) {
            $pivotParentId = $row['__pivot_parent_id'];
            unset($row['__pivot_parent_id']);
            $entity = $this->hydrateRelated($targetMeta, $row);
            $indexed[$pivotParentId][] = $entity;
        }

        foreach ($parents as $parent) {
            $parentId = $this->extractId($parent, $parentMeta);
            $this->setRelationProperty($parent, $relMeta->propertyName, $indexed[$parentId] ?? []);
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

    private function extractParentIds(array $parents, ClassMetadata $meta): array
    {
        $ids = [];
        foreach ($parents as $i => $parent) {
            $ids[$i] = $this->extractId($parent, $meta);
        }
        return $ids;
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
        $bindings = [];
        foreach ($keyValues as $i => $val) {
            $bindings["k_{$i}"] = $val;
        }

        $sql = "SELECT * FROM {$table} WHERE {$keyCol} IN ({$placeholders})";
        return $this->connection->fetchAll($sql, $bindings);
    }

    private function hydrateRelated(ClassMetadata $meta, array $row): Entity
    {
        $idVal = $meta->extractIdentity($row);

        if ($idVal !== null && $this->identityMap->has($meta->class, $idVal)) {
            return $this->identityMap->get($meta->class, $idVal);
        }

        $entity = $this->hydrator->hydrate($meta, $row);

        if ($idVal !== null) {
            $this->identityMap->store($meta->class, $idVal, $entity);
        }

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
        return lcfirst(str_replace('_', '', ucwords($column, '_')));
    }
}

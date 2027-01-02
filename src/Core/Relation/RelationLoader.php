<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Relation;

use KaririCode\ORM\Core\Connection\TransactionRollback;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\UnsupportedRelationTypeException;
use KaririCode\ORM\Exception\UnknownRelationException;
use KaririCode\ORM\Exception\EntityNotFoundByIdException;
use KaririCode\ORM\Core\Mapping\EmbeddedMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Exception\EntityNotFoundException;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\UnitOfWork;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\RelationMetadata;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── RelationLoader ───────────────────────────────────────────────────

/**
 * Loads relations: batched eager loading for many parents, a lazy ghost for
 * one related entity, and the fetch modes of #[Relation] for every entity
 * hydrated.
 *
 * loadEager() collects the keys of all parents, issues one SELECT … IN per
 * relation (a pivot JOIN for many_to_many) and assigns the results, so no
 * relation costs N+1 queries. attachRelations(), which repositories call
 * for the entities they hydrate and this loader for the ones it hydrates,
 * applies fetch: an eager relation is loaded at once, in batch (its targets'
 * eager relations too); a lazy belongs_to gets a ghost of its target when the
 * foreign key is set and points at the target's id; a lazy has_many or
 * many_to_many gets a LazyCollection when the property's type accepts one
 * (iterable, Countable, Traversable, untyped), which selects on first use.
 * A lazy has_one is loaded only on request. Rows already in the IdentityMap
 * are reused; new ones are stored there and, on a loader from
 * withUnitOfWork(), tracked by the unit of work, so changes to related
 * entities are flushed, and given their postLoad once their eager relations
 * are loaded. Accepted types: has_one, has_many, belongs_to, many_to_many and
 * the camelCase aliases.
 *
 * Preconditions: relation names exist on the parent class
 * (UnknownRelationException). Scoped targets and pivots require tenant_id.
 * Relation queries do not filter soft deletes. A lazy ghost is in the IdentityMap from its creation;
 * when its row is missing, the first access throws EntityNotFoundException.
 *
 * Thread-safety: request-scoped through the IdentityMap and unit of work.
 *
 * Side effects: database reads; writes relation properties of the parents.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\Relation;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Identity\IdentityMap;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Relation\RelationLoader;
 *
 * #[Entity(table: 'authors')]
 * final class Author implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public string $name;
 * }
 * #[Entity(table: 'posts')]
 * final class Post implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public int $authorId;
 *     #[Relation(
 *         type: Relation::BELONGS_TO,
 *         targetEntity: Author::class,
 *         foreignKey: 'author_id',
 *     )]
 *     public ?Author $author = null;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE authors (id INTEGER, name TEXT)');
 * $db->execute("INSERT INTO authors VALUES (3, 'Ana')");
 *
 * $loader = new RelationLoader(
 *     new MetadataRegistry(new AttributeReader()),
 *     new ReadonlyHydrator(new TypeRegistry()),
 *     new IdentityMap(),
 *     $db,
 * );
 * $post = new Post();
 * [$post->id, $post->authorId] = [1, 3];
 * $loader->loadEager(parents: [$post], relationName: 'author');
 *
 * assert($post->author?->name === 'Ana');
 * ```
 *
 * References: ADR-005, ADR-018; SPEC-001 §8; Doctrine ORM 3.7, Working with
 * Associations, Extra Lazy Associations.
 *
 * @api
 */
final class RelationLoader
{
    /** Tracks the entities this loader hydrates; see withUnitOfWork(). */
    private ?UnitOfWork $unitOfWork = null;

    /** @var list<Entity> entities the running collection hydrated, settled once it ends */
    private array $loaded = [];

    public function __construct(
        private readonly MetadataRegistry   $metadata,
        private readonly ReadonlyHydrator   $hydrator,
        private readonly IdentityMap        $identityMap,
        private readonly DatabaseConnection $connection,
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
     * Eager-loads a relation for a batch of parent entities: one SELECT for
     * all of them, the results assigned to each.
     *
     * @param list<Entity> $parents
     */
    public function loadEager(array $parents, string $relationName): void
    {
        if ($parents === []) {
            return;
        }

        $parentMeta       = $this->metadata->get($parents[0]::class);
        $relMeta          = $this->findRelationMeta($parentMeta, $relationName);
        [$indexed, $fresh] = $this->collecting(fn(): array => $this->collect(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta));

        foreach ($parents as $parent) {
            $this->setRelationProperty(
                entity: $parent,
                property: $relMeta->propertyName,
                value: $this->valueFor(parent: $parent, parentMeta: $parentMeta, relMeta: $relMeta, indexed: $indexed),
            );
            if (in_array(needle: $relMeta->type, haystack: [Relation::BELONGS_TO, 'belongsTo'], strict: true)) {
                $this->references()?->trackReference($parent, $relMeta->propertyName);
            }
        }

        $this->settle($fresh);
    }

    /**
     * The related entities of one parent, loaded now and not assigned: what a
     * LazyCollection asks for on first use.
     *
     * @return list<Entity>
     */
    public function relatedList(Entity $parent, string $relationName): array
    {
        $parentMeta        = $this->metadata->get($parent::class);
        $relMeta           = $this->findRelationMeta($parentMeta, $relationName);
        [$indexed, $fresh] = $this->collecting(fn(): array => $this->collect(parents: [$parent], parentMeta: $parentMeta, relMeta: $relMeta));
        $value             = $this->valueFor(parent: $parent, parentMeta: $parentMeta, relMeta: $relMeta, indexed: $indexed);

        $this->settle($fresh);

        return is_array($value) ? array_values(array_filter($value, static fn(mixed $item): bool => $item instanceof Entity)) : [];
    }

    /**
     * Applies #[Relation(fetch)] to entities just hydrated: eager relations
     * loaded in batch, lazy ones given a ghost or a LazyCollection. Called
     * before their postLoad.
     *
     * @param list<Entity> $entities
     */
    public function attachRelations(array $entities): void
    {
        $byClass = [];
        foreach ($entities as $entity) {
            $byClass[$entity::class][] = $entity;
        }

        foreach ($byClass as $class => $group) {
            foreach ($this->metadata->get($class)->relations as $relMeta) {
                if ($this->loadsEagerly($relMeta)) {
                    $this->loadEager($group, $relMeta->propertyName);
                } else {
                    array_map(fn(Entity $entity) => $this->wireLazy(entity: $entity, relMeta: $relMeta), $group);
                }
            }
        }
    }

    /**
     * The entity the IdentityMap holds for the id, or a PHP 8.4 lazy ghost of
     * it, stored there at once, whose first property access selects the row.
     * Null when the IdentityMap holds that id for another class of the
     * target's single-table hierarchy, as Doctrine's getReference() answers.
     *
     * @param class-string<Entity> $targetClass
     */
    public function loadLazy(string $targetClass, mixed $foreignKeyValue): ?Entity
    {
        $targetMeta = $this->metadata->get($targetClass);
        if ($targetMeta->rlsEnabled) {
            $this->identityMap->requireTenant();
        }
        $known      = $this->identityMap->get($targetMeta->identityClass(), $foreignKeyValue);
        if ($known !== null) {
            if (!$known instanceof $targetClass) {
                return null;
            }
            $this->references()?->trackKnown($known);

            return $known;
        }

        $generation = $this->identityMap->generation;
        $ghost      = (new \ReflectionClass($targetClass))->newLazyGhost(
            function (Entity $ghost) use ($targetMeta, $foreignKeyValue, $generation): void {
                $this->identityMap->assertCurrent($generation);
                $this->initializeGhost(ghost: $ghost, targetMeta: $targetMeta, id: $foreignKeyValue);
            },
        );
        // In the IdentityMap from the start, so every reference to the row shares the instance
        $this->identityMap->store(class: $targetMeta->identityClass(), id: $foreignKeyValue, entity: $ghost);
        $this->references()?->trackGhost($ghost, $foreignKeyValue);

        return $ghost;
    }

    /** The unit of work, when it notes the references loaded: one of the application's own may not. */
    private function references(): ?ReferenceTracker
    {
        return $this->unitOfWork instanceof ReferenceTracker ? $this->unitOfWork : null;
    }

    // ── Fetch modes ──────────────────────────────────────────────────────

    /** A ghost's initializer: the row hydrated like any other and copied in. */
    private function initializeGhost(Entity $ghost, ClassMetadata $targetMeta, mixed $id): void
    {
        $idCol = $targetMeta->idColumn->columnName;
        // A row of another kind of the hierarchy is not this ghost's
        $kinds = $targetMeta->discriminatorCondition() ?? SqlFragment::empty();
        $row = $this->rows(
            target: $targetMeta,
            sql: "SELECT * FROM {$targetMeta->qualifiedTable()} WHERE {$idCol} = :id" . ($kinds->isEmpty() ? '' : " AND {$kinds->sql}"),
            bindings: ['id' => $id, ...$kinds->bindings],
        )[0] ?? null;

        if ($row === null) {
            $this->identityMap->remove($targetMeta->identityClass(), $id);

            throw EntityNotFoundByIdException::forId($targetMeta->class, $id);
        }

        $this->copyRow(entity: $ghost, meta: $targetMeta, row: $row, raw: false);
        $this->unitOfWork?->trackManaged($ghost, $this->hydrator->extract($targetMeta, $ghost));
        $this->settle([$ghost]);
    }

    /**
     * Gives a ghost that was never initialized the values of its row, without
     * its query, and has the unit of work track it; false for any other
     * entity, which keeps its values. A repository or an eager load that reads
     * the row of an entity in the IdentityMap calls it.
     *
     * @param array<string, mixed> $row
     */
    public function fillGhost(Entity $entity, array $row): bool
    {
        $ref = new \ReflectionClass($entity);
        if (!$ref->isUninitializedLazyObject($entity)) {
            $this->references()?->trackKnown($entity);

            return false;
        }

        $meta = $this->metadata->get($entity::class);
        $this->copyRow(entity: $entity, meta: $meta, row: $row, raw: true);
        $ref->markLazyObjectAsInitialized($entity);
        $this->unitOfWork?->trackManaged($entity, $this->hydrator->extract($meta, $entity));

        return true;
    }

    /**
     * The row hydrated by the type-converting hydrator, then its mapped
     * properties copied into $entity: raw, so a ghost is not initialized by
     * the writes, or plainly from inside its initializer.
     *
     * @param array<string, mixed> $row
     */
    private function copyRow(Entity $entity, ClassMetadata $meta, array $row, bool $raw): void
    {
        $hydrated = $this->hydrator->hydrate($meta, $row);
        $ref      = new \ReflectionClass($meta->class);
        $names    = [
            $meta->idColumn->propertyName,
            ...array_map(static fn(ColumnMetadata $c): string => $c->propertyName, $meta->columns),
            ...array_map(static fn(EmbeddedMetadata $e): string => $e->propertyName, $meta->embedded),
        ];

        foreach ($names as $name) {
            $prop = $ref->getProperty($name);
            $raw
                ? $prop->setRawValueWithoutLazyInitialization($entity, $prop->getValue($hydrated))
                : $prop->setValue($entity, $prop->getValue($hydrated));
        }
    }

    private function wireLazy(Entity $entity, RelationMetadata $relMeta): void
    {
        $property = new \ReflectionProperty($entity, $relMeta->propertyName);

        match ($relMeta->type) {
            Relation::BELONGS_TO, 'belongsTo'                      => $this->wireLazyReference(entity: $entity, relMeta: $relMeta, property: $property),
            Relation::HAS_MANY, 'hasMany', Relation::MANY_TO_MANY, 'belongsToMany' => $this->wireLazyCollection(entity: $entity, relMeta: $relMeta, property: $property),
            // A has_one's target id is on the other side: loaded on request
            default => null,
        };
    }

    /** A ghost of the target, when the foreign key is set, refers to its id and the property can hold it. */
    private function wireLazyReference(Entity $entity, RelationMetadata $relMeta, \ReflectionProperty $property): void
    {
        if ($relMeta->polymorphic) {
            $this->wireLazyMorph(entity: $entity, relMeta: $relMeta, property: $property);

            return;
        }

        $targetId = $this->metadata->get($relMeta->targetEntity)->idColumn->columnName;

        if (in_array(needle: $relMeta->ownerKey, haystack: ['', $targetId], strict: true) && self::accepts(property: $property, class: $relMeta->targetEntity)) {
            $this->assignGhost(entity: $entity, property: $property, targetClass: $relMeta->targetEntity, foreignKey: $this->foreignKeyValue($entity, $relMeta));
        }
    }

    /** A ghost of the class the stored type names, when the type and the key are set. */
    private function wireLazyMorph(Entity $entity, RelationMetadata $relMeta, \ReflectionProperty $property): void
    {
        $type = $this->columnValue($entity, (string) $relMeta->morphType);
        if (!is_string($type)) {
            return;
        }

        $class = $this->metadata->morphMap->classOf($type);
        if (self::accepts(property: $property, class: $class)) {
            $this->assignGhost(entity: $entity, property: $property, targetClass: $class, foreignKey: $this->foreignKeyValue($entity, $relMeta));
        }
    }

    /** @param class-string<Entity> $targetClass */
    private function assignGhost(Entity $entity, \ReflectionProperty $property, string $targetClass, mixed $foreignKey): void
    {
        $target = $foreignKey !== null ? $this->loadLazy($targetClass, $foreignKey) : null;
        if ($target !== null) {
            $property->setValue($entity, $target);
            $this->references()?->trackReference($entity, $property->getName());
        }
    }

    /**
     * Whether a relation loads with the entities that hold it: when its
     * fetch is eager, and for a belongs_to whose target has subclasses in a
     * single-table hierarchy, since a ghost has one class and the row's is
     * known once it is read; Doctrine loads such a target eagerly too.
     */
    private function loadsEagerly(RelationMetadata $relMeta): bool
    {
        if ($relMeta->fetch === RelationLoadMode::EAGER) {
            return true;
        }

        return !$relMeta->polymorphic
            && in_array(needle: $relMeta->type, haystack: [Relation::BELONGS_TO, 'belongsTo'], strict: true)
            && !$this->metadata->get($relMeta->targetEntity)->isLeaf();
    }

    private function wireLazyCollection(Entity $entity, RelationMetadata $relMeta, \ReflectionProperty $property): void
    {
        if (self::accepts(property: $property, class: LazyCollection::class)) {
            $generation = $this->identityMap->generation;
            $property->setValue($entity, new LazyCollection(function () use ($entity, $relMeta, $generation): array {
                $this->identityMap->assertCurrent($generation);

                return $this->relatedList($entity, $relMeta->propertyName);
            }));
        }
    }

    private static function nameAccepts(string $name, string $class): bool
    {
        return match (true) {
            $name === 'mixed', $name === 'object'          => true,
            $name === 'iterable'                          => is_a(object_or_class: $class, class: \Traversable::class, allow_string: true),
            class_exists($name), interface_exists($name)  => is_a(object_or_class: $class, class: $name, allow_string: true),
            default                                       => false,
        };
    }

    /** Whether the property's type can hold an instance of $class (untyped, mixed, iterable for a collection, a supertype). */
    private static function accepts(\ReflectionProperty $property, string $class): bool
    {
        $type = $property->getType();
        if ($type === null) {
            return true;
        }

        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $member) {
            $name = $member instanceof \ReflectionNamedType ? $member->getName() : '';
            if ($name === 'self') {
                $name = $property->getDeclaringClass()->getName();
            }
            if (self::nameAccepts(name: $name, class: $class)) {
                return true;
            }
        }

        return false;
    }

    // ── Collection ───────────────────────────────────────────────────────

    /**
     * Runs a collection with its own list of hydrated entities, so a nested
     * one settles its entities apart.
     *
     * @param \Closure(): array<string, Entity|list<Entity>> $collect
     * @return array{array<string, Entity|list<Entity>>, list<Entity>} the related entities by key, and those hydrated
     */
    private function collecting(\Closure $collect): array
    {
        $outer        = $this->loaded;
        $this->loaded = [];
        try {
            $indexed = $collect();
            $fresh   = $this->loaded;
        } finally {
            $this->loaded = $outer;
        }

        return [$indexed, $fresh];
    }

    /**
     * Entities hydrated by a load get their relations' fetch applied, then
     * their postLoad: Doctrine defers postLoad until the whole load ends.
     *
     * @param list<Entity> $fresh
     */
    private function settle(array $fresh): void
    {
        $this->attachRelations($fresh);
        foreach ($fresh as $entity) {
            $this->unitOfWork?->postLoad($entity);
        }
    }

    /**
     * The related entities of the parents, keyed by parent id (by foreign-key
     * value for belongs_to).
     *
     * @param list<Entity> $parents
     * @return array<string, Entity|list<Entity>>
     */
    private function collect(array $parents, ClassMetadata $parentMeta, RelationMetadata $relMeta): array
    {
        if ($parentMeta->rlsEnabled) {
            $tenant = $this->identityMap->requireTenant();
            foreach ($parents as $parent) {
                if (($this->hydrator->extract($parentMeta, $parent)['tenant_id'] ?? null) !== $tenant) {
                    throw TenantBoundaryException::relationAcrossTenants();
                }
            }
        }
        return match ($relMeta->type) {
            Relation::HAS_ONE, 'hasOne'             => $this->collectHasOne(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
            Relation::HAS_MANY, 'hasMany'           => $this->collectHasMany(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
            Relation::BELONGS_TO, 'belongsTo'       => $relMeta->polymorphic
                ? $this->collectMorphTo(parents: $parents, relMeta: $relMeta)
                : $this->collectBelongsTo(parents: $parents, relMeta: $relMeta),
            Relation::MANY_TO_MANY, 'belongsToMany' => $this->collectManyToMany(parents: $parents, parentMeta: $parentMeta, relMeta: $relMeta),
            default                                 => throw UnsupportedRelationTypeException::named($relMeta->type),
        };
    }

    /**
     * The value of the relation property for one parent: its entity or null
     * for a to-one, its list for a to-many.
     *
     * @param array<string, Entity|list<Entity>> $indexed
     * @return Entity|list<Entity>|null
     */
    private function valueFor(Entity $parent, ClassMetadata $parentMeta, RelationMetadata $relMeta, array $indexed): Entity|array|null
    {
        return match ($relMeta->type) {
            Relation::BELONGS_TO, 'belongsTo' => $relMeta->polymorphic
                ? self::single($indexed[self::morphKey($this->columnValue($parent, (string) $relMeta->morphType), $this->foreignKeyValue($parent, $relMeta))] ?? null)
                : self::relatedFor($indexed, $this->foreignKeyValue($parent, $relMeta)),
            Relation::HAS_ONE, 'hasOne'       => self::single($indexed[self::keyOf($this->extractId($parent, $parentMeta))] ?? null),
            default                           => self::many($indexed[self::keyOf($this->extractId($parent, $parentMeta))] ?? []),
        };
    }

    /** @param Entity|list<Entity>|null $value */
    private static function single(Entity|array|null $value): ?Entity
    {
        return $value instanceof Entity ? $value : null;
    }

    /**
     * @param Entity|list<Entity> $value
     * @return list<Entity>
     */
    private static function many(Entity|array $value): array
    {
        return is_array($value) ? $value : [$value];
    }

    // ── Eager load strategies ────────────────────────────────────────────

    /**
     * @param list<Entity> $parents
     * @return array<string, Entity> by parent id
     */
    private function collectHasOne(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): array {
        $parentIds = $this->extractParentIds($parents, $parentMeta);
        if ($parentIds === []) {
            return [];
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $fkCol      = $relMeta->foreignKey;

        $rows = $this->fetchByKeys(target: $targetMeta, keyCol: $fkCol, keyValues: $parentIds, morph: $this->morphCondition(parentMeta: $parentMeta, relMeta: $relMeta));

        // Index related entities by FK value for O(1) distribution
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[self::keyOf($row[$fkCol] ?? null)] = $this->hydrateRelated($targetMeta, $row);
        }

        return $indexed;
    }

    /**
     * @param list<Entity> $parents
     * @return array<string, list<Entity>> by parent id
     */
    private function collectHasMany(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): array {
        $parentIds = $this->extractParentIds($parents, $parentMeta);
        if ($parentIds === []) {
            return [];
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $fkCol      = $relMeta->foreignKey;

        $rows = $this->fetchByKeys(target: $targetMeta, keyCol: $fkCol, keyValues: $parentIds, morph: $this->morphCondition(parentMeta: $parentMeta, relMeta: $relMeta));

        // Group related entities by FK value
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[self::keyOf($row[$fkCol] ?? null)][] = $this->hydrateRelated($targetMeta, $row);
        }

        return $indexed;
    }

    /**
     * @param list<Entity> $parents
     * @return array<string, Entity> by owner-key value
     */
    private function collectBelongsTo(array $parents, RelationMetadata $relMeta): array
    {
        $fkValues = $this->collectForeignKeys($parents, $relMeta);

        if ($fkValues === []) {
            return [];
        }

        $targetMeta = $this->metadata->get($relMeta->targetEntity);
        $ownerKey   = $relMeta->ownerKey !== '' ? $relMeta->ownerKey : $targetMeta->idColumn->columnName;
        $rows       = $this->fetchByKeys(target: $targetMeta, keyCol: $ownerKey, keyValues: array_values($fkValues));

        // Index by owner key
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[self::keyOf($row[$ownerKey] ?? null)] = $this->hydrateRelated($targetMeta, $row);
        }

        return $indexed;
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
     * @param array<string, Entity|list<Entity>> $indexed
     */
    private static function relatedFor(array $indexed, mixed $fkVal): ?Entity
    {
        return $fkVal === null ? null : self::single($indexed[self::keyOf($fkVal)] ?? null);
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
     * @return array<string, list<Entity>> by parent id
     */
    private function collectManyToMany(
        array $parents,
        ClassMetadata $parentMeta,
        RelationMetadata $relMeta,
    ): array {
        $parentIds = $this->extractParentIds($parents, $parentMeta);

        if ($parentIds === [] || $relMeta->pivotTable === null) {
            return [];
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

        // Of the target's kinds, in a single-table hierarchy
        $kinds = $targetMeta->discriminatorCondition('t.');
        if ($kinds !== null) {
            $sql     .= " AND {$kinds->sql}";
            $bindings = [...$bindings, ...$kinds->bindings];
        }

        // The rows of the pivot belong to the tenant when one of its sides does
        $rows = match (true) {
            $targetMeta->rlsEnabled => $this->rowsOfTenant("{$sql} AND p.tenant_id = :__pivot_tenant AND t.tenant_id = :__tenant_id", [...$bindings, '__pivot_tenant' => $this->identityMap->requireTenant()]),
            $parentMeta->rlsEnabled => $this->rowsOfTenant("{$sql} AND p.tenant_id = :__tenant_id", $bindings),
            default                 => $this->connection->fetchAll($sql, $bindings),
        };

        // Group by parent id
        $indexed = [];
        foreach ($rows as $row) {
            $parentKey = self::keyOf($row['__pivot_parent_id'] ?? null);
            unset($row['__pivot_parent_id']);
            $indexed[$parentKey][] = $this->hydrateRelated($targetMeta, $row);
        }

        return $indexed;
    }

    /**
     * A polymorphic belongs_to: the parents grouped by their stored type, one
     * SELECT per type on the table of the class the MorphMap names.
     *
     * @param list<Entity> $parents
     * @return array<string, Entity> by type and id
     */
    private function collectMorphTo(array $parents, RelationMetadata $relMeta): array
    {
        $byType = [];
        foreach ($parents as $parent) {
            self::collectMorphTarget(
                byType: $byType,
                type: $this->columnValue($parent, (string) $relMeta->morphType),
                id: $this->foreignKeyValue($parent, $relMeta),
            );
        }

        $indexed = [];
        foreach ($byType as $type => $ids) {
            $targetMeta = $this->metadata->get($this->metadata->morphMap->classOf($type));
            $idCol      = $targetMeta->idColumn->columnName;
            foreach ($this->fetchByKeys(target: $targetMeta, keyCol: $idCol, keyValues: array_values($ids)) as $row) {
                $indexed[self::morphKey($type, $row[$idCol] ?? null)] = $this->hydrateRelated($targetMeta, $row);
            }
        }

        return $indexed;
    }

    /**
     * Write directly into the load's local buckets so a growing ID list is never copied per parent.
     *
     * @param array<string, array<string, scalar>> $byType
     */
    private static function collectMorphTarget(array &$byType, mixed $type, mixed $id): void
    {
        if (is_string($type) && is_scalar($id)) {
            $byType[$type][self::keyOf($id)] = $id;
        }
    }

    /** The child-side type condition of a polymorphic has_one or has_many: the parent's alias, or morphClass. */
    private function morphCondition(ClassMetadata $parentMeta, RelationMetadata $relMeta): ?SqlFragment
    {
        if (!$relMeta->polymorphic || $relMeta->morphType === null) {
            return null;
        }

        return SqlFragment::of("{$relMeta->morphType} = :__morph_type", ['__morph_type' => $relMeta->morphClass ?? $this->metadata->morphMap->aliasOf($parentMeta->class)]);
    }

    private static function morphKey(mixed $type, mixed $id): string
    {
        return self::keyOf($type) . '|' . self::keyOf($id);
    }

    /** The value of the property mapped to $column, or null when there is none or it is unset. */
    private function columnValue(Entity $entity, string $column): mixed
    {
        $name = $this->metadata->get($entity::class)->propertyForColumn($column);
        if ($name === null) {
            return null;
        }
        $property = new \ReflectionProperty($entity, $name);

        return $property->isInitialized($entity) ? $property->getValue($entity) : null;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function findRelationMeta(ClassMetadata $meta, string $name): RelationMetadata
    {
        foreach ($meta->relations as $rel) {
            if ($rel->propertyName === $name) {
                return $rel;
            }
        }
        throw UnknownRelationException::named($meta->class, $name);
    }

    /**
     * @param list<Entity> $parents
     * @return list<mixed>
     */
    private function extractParentIds(array $parents, ClassMetadata $meta): array
    {
        // A parent without an id yet has nothing related to fetch
        return array_values(array_filter(
            array_map(fn(Entity $parent): mixed => $this->extractId($parent, $meta), $parents),
            static fn(mixed $id): bool => $id !== null,
        ));
    }

    private function extractId(Entity $entity, ClassMetadata $meta): mixed
    {
        if ($meta->isCompositePk()) {
            // Composite-PK entities cannot serve as relation parents in V4.x —
            // IN () batching requires a scalar key; composite FKs need multi-column IN.
            throw UnsupportedRelationTypeException::named(
                'composite-PK parent in ' . $meta->class,
            );
        }
        $property = new \ReflectionProperty($entity, $meta->idColumn->propertyName);

        return $property->isInitialized($entity) ? $property->getValue($entity) : null;
    }

    /**
     * The target's rows whose $keyCol is one of $keyValues, of the target's
     * kinds in a single-table hierarchy, and of the parent's type when $morph
     * is given.
     *
     * @param list<mixed> $keyValues
     * @return list<array<string, mixed>>
     */
    private function fetchByKeys(ClassMetadata $target, string $keyCol, array $keyValues, ?SqlFragment $morph = null): array
    {
        $placeholders = implode(', ', array_map(
            static fn(int $i) => ":k_{$i}",
            array_keys($keyValues),
        ));
        $sql      = "SELECT * FROM {$target->qualifiedTable()} WHERE {$keyCol} IN ({$placeholders})";
        $bindings = array_combine(array_map(static fn(int $i): string => "k_{$i}", array_keys($keyValues)), $keyValues);

        $bindingSets = [$bindings];
        foreach ([$morph, $target->discriminatorCondition()] as $condition) {
            if ($condition !== null) {
                $sql          .= " AND {$condition->sql}";
                $bindingSets[] = $condition->bindings;
            }
        }
        $bindings = array_merge(...$bindingSets);

        return $this->rows(target: $target, sql: $sql, bindings: $bindings);
    }

    /**
     * @param array<string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    private function rows(ClassMetadata $target, string $sql, array $bindings): array
    {
        return $target->rlsEnabled
            ? $this->rowsOfTenant("{$sql} AND tenant_id = :__tenant_id", $bindings)
            : $this->connection->fetchAll($sql, $bindings);
    }

    /**
     * Runs a SELECT that names :__tenant_id with the tenant active on the
     * connection, which row-level security needs.
     *
     * @param array<string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    private function rowsOfTenant(string $sql, array $bindings): array
    {
        $tenant = $this->identityMap->requireTenant();
        $this->connection->setTenantId($tenant);
        $this->connection->beginTransaction();
        try {
            $rows = $this->connection->fetchAll($sql, [...$bindings, '__tenant_id' => $tenant]);
            $this->connection->commit();
        } catch (\Throwable $failure) {
            TransactionRollback::afterFailure($this->connection, $failure);
            throw $failure;
        }

        return $rows;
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
        $known = $idVal !== null ? $this->identityMap->get($meta->identityClass(), $idVal) : null;

        if ($known !== null) {
            // A ghost waiting for this row takes it now, sparing its own query
            if ($this->fillGhost($known, $row)) {
                $this->loaded[] = $known;
            }

            return $known;
        }

        // A single-table hierarchy's row is hydrated as the class its discriminator names
        $meta   = $this->metadata->forRow($meta, $row);
        $entity = $this->hydrator->hydrate($meta, $row);

        if ($idVal !== null) {
            $this->identityMap->store(class: $meta->identityClass(), id: $idVal, entity: $entity);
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

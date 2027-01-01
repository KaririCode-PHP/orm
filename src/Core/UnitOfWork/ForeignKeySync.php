<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\RelationMetadata;

// ── ForeignKeySync ───────────────────────────────────────────────────

/**
 * Which side of its relations gives an entity its foreign keys.
 *
 * Three sides name the row a key refers to: the key itself, the reference
 * of a belongs_to, and a parent whose has_many or has_one holds the entity.
 * The side that changed gives the key, in this order:
 *
 * 1. a reference that holds another entity;
 * 2. a parent whose collection gained the entity;
 * 3. the key, when the application changed it;
 * 4. a reference set to null, which clears the key;
 * 5. a parent whose collection still holds the entity, when the parent that
 *    had the key let it go.
 *
 * Of several parents the last one gives it. A side that was only read
 * changes nothing, and neither does a collection that still holds the
 * entity while its key names another row. A polymorphic key is the id with
 * the type: both are written, or neither. A giver that has no id yet is
 * returned, and sync() is called again after its insert.
 *
 * Preconditions: hold() was called for each collection in memory before the
 * sync() of a flush; entities are of mapped classes.
 *
 * Thread-safety: keeps what each side said at the last sync for as long as
 * the entity lives; one per RelationCascade.
 *
 * Side effects: writes foreign-key properties; reads the row of a ghost only
 * when the key takes another column than its id.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\Relation;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
 *
 * #[Entity(table: 'customers')]
 * final class Customer implements EntityContract
 * {
 *     #[Id(strategy: 'identity')] public int $id;
 * }
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public ?int $customerId = null;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Customer::class)]
 *     public ?Customer $customer = null;
 * }
 *
 * $keys = new ForeignKeySync(new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));
 * $order = new Order();
 * $order->customer = new Customer();
 *
 * assert($keys->sync($order) === [$order->customer] && $order->customerId === null);
 *
 * $order->customer->id = 3;   // what its insert gives
 *
 * assert($keys->sync($order) === [] && $order->customerId === 3);
 * ```
 *
 * References: ADR-018; SPEC-001 §8.4.
 *
 * @internal the key rules of RelationCascade
 */
final class ForeignKeySync
{
    /** @var \WeakMap<Entity, array<string, Entity|null>> what each belongs_to held when it was read or last synced */
    private \WeakMap $references;

    /** @var \WeakMap<Entity, mixed> the ids of ghosts, known before their rows are read */
    private \WeakMap $ghostIds;

    /** @var \WeakMap<Entity, list<array{Entity, RelationMetadata}>> child → the parents whose collections hold it */
    private \WeakMap $holders;

    /**
     * Child → the parents that held it at the last sync, when its key did not name them all: the key's column, the
     * parent, and whether the key named it.
     *
     * @var \WeakMap<Entity, list<array{string, \WeakReference<Entity>, bool}>>
     */
    private \WeakMap $contested;

    public function __construct(
        private readonly MetadataRegistry $metadata,
        private readonly ReadonlyHydrator $hydrator,
    ) {
        /** @var \WeakMap<Entity, array<string, Entity|null>> $references */
        $references = new \WeakMap();
        /** @var \WeakMap<Entity, mixed> $ghostIds */
        $ghostIds = new \WeakMap();
        /** @var \WeakMap<Entity, list<array{string, \WeakReference<Entity>, bool}>> $contested */
        $contested = new \WeakMap();

        $this->references = $references;
        $this->ghostIds   = $ghostIds;
        $this->contested  = $contested;
        $this->forget();
    }

    // ── What each side says ──────────────────────────────────────────────

    /** Notes what the relation property holds now as the reference its foreign key stands for. */
    public function trackReference(Entity $entity, string $property): void
    {
        /** @var mixed $held */
        $held             = (new \ReflectionProperty($entity, $property))->getValue($entity);
        $known            = $this->references[$entity] ?? [];
        $known[$property] = $held instanceof Entity ? $held : null;

        $this->references[$entity] = $known;
    }

    /** Notes the id of a ghost, for the keys of the entities that take it as reference. */
    public function trackGhost(Entity $ghost, mixed $id): void
    {
        $this->ghostIds[$ghost] = $id;
    }

    /** Notes that a has_many or has_one of $parent holds $child. */
    public function hold(Entity $child, Entity $parent, RelationMetadata $relation): void
    {
        $holder   = [$parent, $relation];
        $others   = array_filter($this->holdersOf($child), static fn(array $other): bool => $other !== $holder);
        $others[] = $holder;

        $this->holders[$child] = array_values($others);
    }

    /** @return list<Entity> the parents $child takes its keys from as long as no side but them changed: the last one of each key */
    public function parentsOf(Entity $child): array
    {
        $parents = [];
        foreach ($this->holdersOf($child) as [$parent, $relation]) {
            $parents[$relation->foreignKey] = $parent;
        }

        return array_values($parents);
    }

    /**
     * Forgets the parents noted for $children, whose collections are about to be read again.
     *
     * @param iterable<Entity> $children
     */
    public function release(iterable $children): void
    {
        foreach ($children as $child) {
            unset($this->holders[$child]);
        }
    }

    /** Forgets the parents noted by hold(); what each side said at the last sync stays. */
    public function forget(): void
    {
        /** @var \WeakMap<Entity, list<array{Entity, RelationMetadata}>> $holders */
        $holders = new \WeakMap();

        $this->holders = $holders;
    }

    /** @return list<array{Entity, RelationMetadata}> */
    private function holdersOf(Entity $child): array
    {
        $holders = $this->holders[$child] ?? null;

        return $holders ?? [];
    }

    // ── The keys ─────────────────────────────────────────────────────────

    /**
     * Writes the keys of $entity that a side of it changed, and notes what
     * each side says now.
     *
     * @param array<string, mixed>|null $row the entity's row, as last read or written; null for a new entity
     * @return list<Entity> the givers that have no id yet; their keys are as they were
     */
    public function sync(Entity $entity, ?array $row = null): array
    {
        $references = $this->changedReferences($entity);
        if ($references === [] && !isset($this->contested[$entity]) && $this->parentsAgree($entity, isNew: $row === null)) {
            return [];
        }

        $awaited = $this->write($entity, $this->givers(entity: $entity, references: $references, row: $row));
        $this->noteReferences($entity, $references);
        $this->noteParents($entity);

        return $awaited;
    }

    /**
     * What gives each key: the sides from the weakest to the strongest, each
     * in the place of the one before it. A key changed by hand stands between
     * the first two and the last two.
     *
     * @param list<array{Entity|null, RelationMetadata}> $references those that changed
     * @param array<string, mixed>|null $row
     * @return array<string, array{Entity|null, RelationMetadata}> by key column
     */
    private function givers(Entity $entity, array $references, ?array $row): array
    {
        $parents = $this->givingParents($entity, $row);
        $cleared = array_filter($references, static fn(array $held): bool => $held[0] === null);
        $givers  = [];
        foreach ([...$parents['left'], ...$cleared] as $giver) {
            if (!$this->keyChanged(entity: $entity, relation: $giver[1], row: $row ?? [])) {
                $givers[$giver[1]->foreignKey] = $giver;
            }
        }
        foreach ([...$parents['gained'], ...array_filter($references, static fn(array $held): bool => $held[0] !== null)] as $giver) {
            $givers[$giver[1]->foreignKey] = $giver;
        }

        return $givers;
    }

    /** @return list<array{Entity|null, RelationMetadata}> what the belongs_to relations hold, where it is not what they held */
    private function changedReferences(Entity $entity): array
    {
        $known   = $this->references[$entity] ?? [];
        $changed = [];
        foreach ($this->metadata->get($entity::class)->relations as $relation) {
            if (!self::isBelongsTo($relation)) {
                continue;
            }
            $property = new \ReflectionProperty($entity, $relation->propertyName);
            if (!$property->isInitialized($entity)) {
                continue;
            }
            /** @var mixed $held */
            $held = $property->getValue($entity);
            if (($held === null || $held instanceof Entity) && $held !== ($known[$relation->propertyName] ?? null)) {
                $changed[] = [$held, $relation];
            }
        }

        return $changed;
    }

    /** Whether the key of the entity names every parent that holds it; a new one has no row that says so. */
    private function parentsAgree(Entity $entity, bool $isNew): bool
    {
        $holders = $this->holdersOf($entity);

        return $holders === [] || (!$isNew && array_all($holders, fn(array $holder): bool => $this->names(entity: $entity, giver: $holder[0], relation: $holder[1]) === true));
    }

    /**
     * The parents whose collections gained the entity, and those left with it
     * when the one that had the key let it go.
     *
     * @param array<string, mixed>|null $row
     * @return array{gained: list<array{Entity, RelationMetadata}>, left: list<array{Entity, RelationMetadata}>}
     */
    private function givingParents(Entity $entity, ?array $row): array
    {
        $gained = $left = [];
        foreach ($this->holdersOf($entity) as [$parent, $relation]) {
            if ($row !== null && ($this->names(entity: $entity, giver: $parent, relation: $relation) === true || $this->rowNames(row: $row, parent: $parent, relation: $relation))) {
                continue;
            }
            if (!$this->heldBefore(entity: $entity, parent: $parent, column: $relation->foreignKey)) {
                $gained[] = [$parent, $relation];
            } elseif ($this->wasLetGo($entity, $relation->foreignKey)) {
                $left[] = [$parent, $relation];
            }
        }

        return ['gained' => $gained, 'left' => $left];
    }

    /**
     * Whether $parent is the one in the row, whose collection held the entity before its key changed.
     *
     * @param array<string, mixed> $row
     */
    private function rowNames(array $row, Entity $parent, RelationMetadata $relation): bool
    {
        $meta = $this->metadata->get($parent::class);
        /** @var mixed $id */
        $id = $this->hydrator->extract($meta, $parent)[$meta->idColumn->columnName] ?? null;

        return $id !== null
            && self::same($row[$relation->foreignKey] ?? null, $id)
            && (!$relation->polymorphic || self::same($row[(string) $relation->morphType] ?? null, $this->typeOf($parent, $relation)));
    }

    /** Whether the collection of $parent held the entity at the last sync, when its key did not name all that did. */
    private function heldBefore(Entity $entity, Entity $parent, string $column): bool
    {
        return array_any($this->contestedKey($entity, $column), static fn(array $held): bool => $held[1]->get() === $parent);
    }

    /** Whether the parent that the key named at the last sync held the entity then, and does no more. */
    private function wasLetGo(Entity $entity, string $column): bool
    {
        $holders = array_filter($this->holdersOf($entity), static fn(array $holder): bool => $holder[1]->foreignKey === $column);
        $holders = array_column($holders, 0);

        return array_any(
            $this->contestedKey($entity, $column),
            static fn(array $held): bool => $held[2] && !in_array(needle: $held[1]->get(), haystack: $holders, strict: true),
        );
    }

    /** @return array<int, array{string, \WeakReference<Entity>, bool}> */
    private function contestedKey(Entity $entity, string $column): array
    {
        $contested = $this->contested[$entity] ?? null;

        return array_filter($contested ?? [], static fn(array $held): bool => $held[0] === $column);
    }

    /**
     * Whether the key differs from the row; one that the row lacks does not.
     *
     * @param array<string, mixed> $row
     */
    private function keyChanged(Entity $entity, RelationMetadata $relation, array $row): bool
    {
        $current = $this->hydrator->extract($this->metadata->get($entity::class), $entity);

        return array_any(
            [$relation->foreignKey, ...($relation->polymorphic ? [(string) $relation->morphType] : [])],
            static fn(string $column): bool => array_key_exists($column, $row) && ($current[$column] ?? null) !== $row[$column],
        );
    }

    /**
     * @param array<string, array{Entity|null, RelationMetadata}> $givers
     * @return list<Entity> those that have no id yet
     */
    private function write(Entity $entity, array $givers): array
    {
        $awaited = [];
        foreach ($givers as [$giver, $relation]) {
            $key = $this->keyOf($giver, $relation);
            if ($giver !== null && $key === null && $this->awaitsId(entity: $entity, giver: $giver, relation: $relation)) {
                $awaited[] = $giver;
            }
            /** @var mixed $value */
            foreach ($key ?? [] as $column => $value) {
                $this->writeColumn(entity: $entity, column: $column, value: $value);
            }
        }

        return $awaited;
    }

    /** @param list<array{Entity|null, RelationMetadata}> $references one whose key could not be written yet stays a change */
    private function noteReferences(Entity $entity, array $references): void
    {
        foreach ($references as [$target, $relation]) {
            if ($target === null || $this->names(entity: $entity, giver: $target, relation: $relation) === true) {
                $this->trackReference($entity, $relation->propertyName);
            }
        }
    }

    /** Notes the parents that hold the entity, when its key does not name them all. */
    private function noteParents(Entity $entity): void
    {
        $noted = [];
        foreach ($this->holdersOf($entity) as [$parent, $relation]) {
            $named = $this->names(entity: $entity, giver: $parent, relation: $relation);
            if ($named !== null) {
                $noted[] = [$relation->foreignKey, \WeakReference::create($parent), $named];
            }
        }

        unset($this->contested[$entity]);
        if (!array_all($noted, static fn(array $held): bool => $held[2])) {
            $this->contested[$entity] = $noted;
        }
    }

    // ── Ids and columns ──────────────────────────────────────────────────

    /** Whether the key of the entity is the one a relation to $giver means; null while the giver's id is not known. */
    private function names(Entity $entity, Entity $giver, RelationMetadata $relation): ?bool
    {
        $key  = $this->keyOf($giver, $relation);
        $meta = $this->metadata->get($entity::class);

        return $key === null
            ? null
            : array_all($key, fn(mixed $value, string $column): bool => $meta->propertyForColumn($column) === null || self::same($this->valueOf($entity, $column), $value));
    }

    /**
     * The columns a relation to $giver sets, with their values: its id and,
     * when polymorphic, its type; nulls for no giver. Null while the id is
     * not known.
     *
     * @return array<string, mixed>|null
     */
    private function keyOf(?Entity $giver, RelationMetadata $relation): ?array
    {
        /** @var mixed $id */
        $id = $giver === null ? null : $this->idOf($giver, $relation);
        if ($giver !== null && $id === null) {
            return null;
        }

        $key = [$relation->foreignKey => $id];
        if ($relation->polymorphic) {
            $key[(string) $relation->morphType] = $giver === null ? null : $this->typeOf($giver, $relation);
        }

        return $key;
    }

    /** The type a polymorphic relation stores: the MorphMap's alias, or what the parent's relation declares. */
    private function typeOf(Entity $giver, RelationMetadata $relation): string
    {
        $declared = self::isBelongsTo($relation) ? null : $relation->morphClass;

        return $declared ?? $this->metadata->morphMap->aliasOf($giver::class);
    }

    /** What a key takes from $giver, a ghost's id without reading its row; null when it has none yet, or a composite id. */
    private function idOf(Entity $giver, RelationMetadata $relation): mixed
    {
        $meta  = $this->metadata->get($giver::class);
        $owner = self::ownerKey($meta, $relation);
        if ($owner !== $meta->idColumn->columnName) {
            return $this->valueOf($giver, $owner);
        }
        if ($meta->isCompositePk()) {
            return null;
        }
        if ((new \ReflectionClass($giver))->isUninitializedLazyObject($giver)) {
            return $this->ghostIds[$giver] ?? null;
        }

        return $this->valueOf($giver, $owner);
    }

    /** The column of the giver whose value the key takes: a belongs_to may name another than the id, as it is read by. */
    private static function ownerKey(ClassMetadata $meta, RelationMetadata $relation): string
    {
        $named = self::isBelongsTo($relation) && !$relation->polymorphic && $meta->propertyForColumn($relation->ownerKey) !== null;

        return $named ? $relation->ownerKey : $meta->idColumn->columnName;
    }

    /**
     * Whether an updatable column of the entity takes what $giver has not got
     * yet: its insert gives it, or a callback before that. A composite id
     * never gives a key.
     */
    private function awaitsId(Entity $entity, Entity $giver, RelationMetadata $relation): bool
    {
        return !$this->metadata->get($giver::class)->isCompositePk()
            && array_any(
                $this->metadata->get($entity::class)->updatableColumns(),
                static fn(ColumnMetadata $column): bool => in_array(needle: $column->columnName, haystack: [$relation->foreignKey, $relation->morphType], strict: true),
            );
    }

    /** $value into the property of $entity mapped to $column, when there is one and it holds another: it may be readonly. */
    private function writeColumn(Entity $entity, string $column, mixed $value): void
    {
        $property = $this->metadata->get($entity::class)->propertyForColumn($column);
        if ($property !== null && !self::same($this->valueOf($entity, $column), $value)) {
            (new \ReflectionProperty($entity, $property))->setValue($entity, $value);
        }
    }

    /** The value of the property of $entity mapped to $column; null when there is none or it is unset. */
    private function valueOf(Entity $entity, string $column): mixed
    {
        $name = $this->metadata->get($entity::class)->propertyForColumn($column);
        if ($name === null) {
            return null;
        }
        $property = new \ReflectionProperty($entity, $name);

        return $property->isInitialized($entity) ? $property->getValue($entity) : null;
    }

    /** Whether two ids or type names are the same one: 7 and "7" are, and two equal value objects. */
    private static function same(mixed $one, mixed $other): bool
    {
        return match (true) {
            is_scalar($one) && is_scalar($other) => (string) $one === (string) $other,
            is_object($one) && is_object($other) => $one === $other || serialize($one) === serialize($other),
            default                              => $one === $other,
        };
    }

    private static function isBelongsTo(RelationMetadata $relation): bool
    {
        return in_array(needle: $relation->type, haystack: [Relation::BELONGS_TO, 'belongsTo'], strict: true);
    }
}

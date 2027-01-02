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
use KaririCode\ORM\Exception\PropertyNotWritableException;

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
 * entity while its key names another row, or gains it while its key names
 * that parent already. A polymorphic key is the id with the type: both are
 * written, or neither. A giver that has no id yet is returned, and sync()
 * is called again after its insert.
 *
 * A removed entity that is persisted again gets another row. An entity whose
 * key was set while it had the old one follows it, by a reference or a parent
 * that has not changed. Coming back is no gain: a parent that held the entity
 * already when one of the two was removed gives it no other key than that,
 * or its first one.
 *
 * Preconditions: IdHistory knows the inserts of the flush, and hold() was
 * called for each collection in memory, before sync(); noteKeys() for each
 * UPDATE; entities are of mapped classes.
 *
 * Thread-safety: keeps what each side said at the last sync for as long as
 * the entity lives; one per RelationCascade.
 *
 * Side effects: writes foreign-key properties; reads the row of a ghost only
 * when the key takes another column than its id, or another session made it.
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
 * use KaririCode\ORM\Core\UnitOfWork\IdHistory;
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
 * $metadata = new MetadataRegistry(new AttributeReader());
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 * $keys = new ForeignKeySync($metadata, $hydrator, new IdHistory($metadata, $hydrator));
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
 * References: ADR-018; SPEC-001 §8.4, §8.5.
 *
 * @internal the key rules of RelationCascade
 */
final class ForeignKeySync
{
    /** @var \WeakMap<Entity, array<string, Entity|null>> what each belongs_to held when it was read or last synced */
    private \WeakMap $references;

    /** @var \WeakMap<Entity, array<string, int>> by column, the flush in which the key was set for a row that there was then, and by '' that of the other keys; only since there are removals */
    private \WeakMap $setIn;

    /** @var array<int, array<string, true>> by spl_object_id and column, the keys given in this flush that are as in the row, but for another row than that */
    private array $again = [];

    /** @var \WeakMap<Entity, list<array{Entity, RelationMetadata, bool}>> child → the parents whose collections hold it, and whether they did already when one of the two was removed */
    private \WeakMap $holders;

    /**
     * Child → the parents that held it at the last sync, for each key that did not name them all: the key's column,
     * the parent, and whether the key named it.
     *
     * @var \WeakMap<Entity, list<array{string, \WeakReference<Entity>, bool}>>
     */
    private \WeakMap $contested;

    public function __construct(
        private readonly MetadataRegistry $metadata,
        private readonly ReadonlyHydrator $hydrator,
        private readonly IdHistory $ids,
    ) {
        /** @var \WeakMap<Entity, array<string, Entity|null>> $references */
        $references = new \WeakMap();
        /** @var \WeakMap<Entity, array<string, int>> $setIn */
        $setIn = new \WeakMap();
        /** @var \WeakMap<Entity, list<array{string, \WeakReference<Entity>, bool}>> $contested */
        $contested = new \WeakMap();

        $this->references = $references;
        $this->setIn      = $setIn;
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

    /** Notes what each belongs_to holds as read: that another session read it is no change. */
    public function trackReferences(Entity $entity): void
    {
        foreach ($this->metadata->get($entity::class)->relations as $relation) {
            if (self::isBelongsTo($relation) && self::heldBy($entity, $relation->propertyName) !== false) {
                $this->trackReference($entity, $relation->propertyName);
            }
        }
    }

    /** Notes that the keys of $entity name rows that there are now: its own was read, or is its first. */
    public function noteRow(Entity $entity): void
    {
        if ($this->ids->flush > 0) {
            $this->setIn[$entity] = ['' => $this->ids->flush];
        }
    }

    /**
     * Notes the keys in $columns, which the flush updates: each names a row that there is now.
     *
     * @param list<string> $columns
     */
    public function noteKeys(Entity $entity, array $columns): void
    {
        if ($this->ids->flush > 0) {
            $this->setIn[$entity] = [...$this->notesOn($entity), ...array_fill_keys($columns, $this->ids->flush)];
        }
    }

    /** Notes that a has_many or has_one of $parent holds $child; $before when it did already as one of the two was removed. */
    public function hold(Entity $child, Entity $parent, RelationMetadata $relation, bool $before = false): void
    {
        $this->holders[$child] = [...$this->holdersOf($child), [$parent, $relation, $before]];
    }

    /** @return list<Entity> the parents that $child takes its keys from as it is inserted, unless its references give them */
    public function parentsOf(Entity $child): array
    {
        $giving  = $this->givingParents($child, null);
        $parents = [];
        foreach ([...$giving['left'], ...$giving['gained']] as [$parent, $relation]) {
            $parents[$relation->foreignKey] = $parent;
        }

        return array_values($parents);
    }

    /**
     * Forgets the parents noted by hold(), or those that $keep does not say; what each side said at the last sync stays.
     *
     * @param (\Closure(Entity, Entity, RelationMetadata): bool)|null $keep takes a child, a parent and its relation
     */
    public function forget(?\Closure $keep = null): void
    {
        /** @var \WeakMap<Entity, list<array{Entity, RelationMetadata, bool}>> $holders */
        $holders = new \WeakMap();
        if ($keep !== null) {
            foreach ($this->holders as $child => $noted) {
                $holders[$child] = array_values(array_filter($noted, static fn(array $holder): bool => $keep($child, $holder[0], $holder[1])));
            }
        }

        $this->holders = $holders;
        $this->again   = [];
    }

    /** @return list<array{Entity, RelationMetadata, bool}> */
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
        $isFirst    = $row === null && $this->ids->insert($entity);
        $awaited    = [];
        $references = $this->changedReferences($entity, $row);
        if ($references !== [] || isset($this->contested[$entity]) || !$this->parentsAgree($entity, $row)) {
            $giving  = array_values(array_filter($references, fn(array $held): bool => $held[0] === null || !$this->ids->staysAway($held[0])));
            $givers  = $this->givers(entity: $entity, references: $giving, parents: $this->givingParents($entity, $row), row: $row);
            $awaited = $this->write(entity: $entity, givers: $givers, row: $row);
            $this->noteReferences($entity, $references);
            $this->noteParents(entity: $entity, awaited: $awaited, row: $row);
        }
        if ($isFirst) {
            $this->noteRow($entity);
        }

        return array_values($awaited);
    }

    /**
     * Whether a parent that holds $child has it, or will have it after the flush: the key names the parent, or its
     * collection, which gives keys when it cascades persist, gained the child. A child that went to another parent is
     * in a collection that is out of date; one without a row did when its reference says so.
     *
     * @param array{Entity, RelationMetadata, bool} $holder the parent, its relation, and whether it held the child already when one of the two was removed
     * @param array<string, mixed>|null $row the child's row, as last read or written; null for none
     */
    public function isParent(Entity $child, array $holder, ?array $row): bool
    {
        [$parent, $relation] = $holder;
        $gains  = $row !== null && in_array(needle: 'persist', haystack: $relation->cascade, strict: true) && $this->claimOnRow(entity: $child, holder: $holder, row: $row) === 'gained';
        $givers = $this->givers(
            entity: $child,
            references: array_values(array_filter($this->changedReferences($child, $row), fn(array $held): bool => $held[0] === null || !$this->ids->isGone($held[0]))),
            parents: ['gained' => $gains ? [[$parent, $relation]] : [], 'left' => []],
            row: $row,
        );

        $giver  = $givers[$relation->foreignKey][0] ?? null;

        return match (true) {
            $giver !== null                       => $giver === $parent,
            $row === null                         => true,
            isset($givers[$relation->foreignKey]) => false,
            default                               => $this->namesRow(entity: $child, giver: $parent, relation: $relation, row: $row) === true,
        };
    }

    /**
     * The columns of the keys that the row has to be given again, although they are the same: the row that they named
     * is gone, and the database may have cleared them with it (ON DELETE SET NULL).
     *
     * @return list<string>
     */
    public function keysToWrite(Entity $entity): array
    {
        $again = $this->again[spl_object_id($entity)] ?? [];

        return $again === [] ? [] : array_values(array_filter(array_keys($again), fn(string $column): bool => $this->valueOf($entity, $column) !== null));
    }

    /**
     * What gives each key: the sides from the weakest to the strongest, each
     * in the place of the one before it. A key changed by hand stands between
     * the first two and the last two. A reference to an entity without a row
     * gives none, and stays a change until that gets one.
     *
     * @param list<array{Entity|null, RelationMetadata, bool}> $references those that changed, and give a key
     * @param array{gained: list<array{Entity, RelationMetadata}>, left: list<array{Entity, RelationMetadata}>} $parents those that give a key
     * @param array<string, mixed>|null $row
     * @return array<string, array{Entity|null, RelationMetadata}> by key column
     */
    private function givers(Entity $entity, array $references, array $parents, ?array $row): array
    {
        $givers = [];
        foreach ([...$parents['left'], ...array_filter($references, static fn(array $held): bool => !$held[2])] as $giver) {
            if (!$this->keyChanged(entity: $entity, relation: $giver[1], row: $row ?? [])) {
                $givers[$giver[1]->foreignKey] = [$giver[0], $giver[1]];
            }
        }
        foreach ([...$parents['gained'], ...array_filter($references, static fn(array $held): bool => $held[2])] as $giver) {
            $givers[$giver[1]->foreignKey] = [$giver[0], $giver[1]];
        }

        return $givers;
    }

    /**
     * What the belongs_to relations hold, where it is not what they held, or
     * is but has another row; with whether it is another entity, which a key
     * changed by hand does not outdo.
     *
     * @param array<string, mixed>|null $row
     * @return list<array{Entity|null, RelationMetadata, bool}>
     */
    private function changedReferences(Entity $entity, ?array $row): array
    {
        $known   = $this->references[$entity] ?? [];
        $changed = [];
        foreach ($this->metadata->get($entity::class)->relations as $relation) {
            $held = self::isBelongsTo($relation) ? self::heldBy($entity, $relation->propertyName) : false;
            $same = $held === ($known[$relation->propertyName] ?? null);
            if ($held !== false && (!$same || ($held !== null && $this->hasToFollow(entity: $entity, giver: $held, relation: $relation, row: $row)))) {
                $changed[] = [$held, $relation, !$same && $held !== null];
            }
        }

        return $changed;
    }

    /** The entity in the property, null for none, or false when the property is unset or holds something else. */
    private static function heldBy(Entity $entity, string $property): Entity|false|null
    {
        $property = new \ReflectionProperty($entity, $property);
        /** @var mixed $held */
        $held = $property->isInitialized($entity) ? $property->getValue($entity) : false;

        return $held === null || $held instanceof Entity ? $held : false;
    }

    /**
     * Whether the key of the entity names the row of every parent that holds it; a new one has no row that says so.
     *
     * @param array<string, mixed>|null $row
     */
    private function parentsAgree(Entity $entity, ?array $row): bool
    {
        $holders = $this->holdersOf($entity);

        return $holders === [] || ($row !== null && array_all($holders, fn(array $holder): bool => $this->namesRow(entity: $entity, giver: $holder[0], relation: $holder[1], row: $row) === true));
    }

    /**
     * The parents whose collections gained the entity, and those left with it.
     *
     * @param array<string, mixed>|null $row
     * @return array{gained: list<array{Entity, RelationMetadata}>, left: list<array{Entity, RelationMetadata}>}
     */
    private function givingParents(Entity $entity, ?array $row): array
    {
        $giving = ['gained' => [], 'left' => []];
        foreach ($this->holdersOf($entity) as $holder) {
            $gives = $row === null ? $this->claimOnNew($entity, $holder) : $this->claimOnRow(entity: $entity, holder: $holder, row: $row);
            if ($gives !== null) {
                $giving[$gives][] = [$holder[0], $holder[1]];
            }
        }

        return $giving;
    }

    /**
     * What it is to a parent that it holds an entity without a row: one that held it already when one of the two was
     * removed is left with it, and keeps to a key that names another row.
     *
     * @param array{Entity, RelationMetadata, bool} $holder
     * @return 'gained'|'left'|null null when it gives no key
     */
    private function claimOnNew(Entity $entity, array $holder): ?string
    {
        [$parent, $relation, $before] = $holder;
        if (!$before) {
            return 'gained';
        }

        return $this->valueOf($entity, $relation->foreignKey) === null || $this->hasToFollow(entity: $entity, giver: $parent, relation: $relation, row: null) ? 'left' : null;
    }

    /**
     * What it is to a parent that it holds an entity with a row. The parent in the row gives its key only when it
     * has another row itself; one that held the entity before, when the parent that had the key let it go, or when it
     * gets its row now and no parent has the key.
     *
     * @param array{Entity, RelationMetadata, bool} $holder
     * @param array<string, mixed> $row
     * @return 'gained'|'left'|null null when it gives no key
     */
    private function claimOnRow(Entity $entity, array $holder, array $row): ?string
    {
        [$parent, $relation, $before] = $holder;
        $seen = $this->heldBefore(entity: $entity, parent: $parent, column: $relation->foreignKey);

        return match (true) {
            $this->hasToFollow(entity: $entity, giver: $parent, relation: $relation, row: $row) => 'left',
            $this->hadTheKey(entity: $entity, holder: $holder, row: $row) => null,
            !$before && !$seen => 'gained',
            default => $this->wasLetGo($entity, $relation->foreignKey) || $this->givesTheFirstKey(entity: $entity, holder: $holder, row: $row) ? 'left' : null,
        };
    }

    /**
     * Whether the entity has no key, and a parent that held it as one of the two was removed gets its row in this
     * flush; not if a flush saw that the key was cleared.
     *
     * @param array{Entity, RelationMetadata, bool} $holder
     * @param array<string, mixed> $row
     */
    private function givesTheFirstKey(Entity $entity, array $holder, array $row): bool
    {
        [$parent, $relation, $before] = $holder;

        return $before
            && !isset($row[$relation->foreignKey])
            && $this->ids->isInsert($parent)
            && !$this->heldBefore(entity: $entity, parent: $parent, column: $relation->foreignKey);
    }

    /**
     * Whether the key names the row of the parent, or did in $row: its collection held the entity before the key
     * changed. Not one that got its row later: that key is of another with the same id.
     *
     * @param array{Entity, RelationMetadata, bool} $holder
     * @param array<string, mixed> $row
     */
    private function hadTheKey(Entity $entity, array $holder, array $row): bool
    {
        [$parent, $relation] = $holder;
        if ($this->namesRow(entity: $entity, giver: $parent, relation: $relation, row: $row) === true) {
            return true;
        }
        $meta = $this->metadata->get($parent::class);

        return !$this->ids->isInsert($parent)
            && !$this->isOlder(entity: $entity, column: $relation->foreignKey, giver: $parent)
            && $this->rowNames(row: $row, giver: $parent, relation: $relation, id: $this->hydrator->extract($meta, $parent)[$meta->idColumn->columnName] ?? null);
    }

    /**
     * Whether the key of the entity was set for a row that $giver had before it got the one that it has, or gets now.
     *
     * @param array<string, mixed>|null $row
     */
    private function hasToFollow(Entity $entity, Entity $giver, RelationMetadata $relation, ?array $row): bool
    {
        /** @var mixed $id */
        $id = $this->ids->flush === 0 ? null : $this->ids->lostRow($giver, $this->keySince($entity, $relation->foreignKey));

        return $id !== null
            && $this->rowNames(row: $row ?? $this->hydrator->extract($this->metadata->get($entity::class), $entity), giver: $giver, relation: $relation, id: $id);
    }

    /**
     * Whether the key in the row is that of $giver with the id $id.
     *
     * @param array<string, mixed> $row
     */
    private function rowNames(array $row, Entity $giver, RelationMetadata $relation, mixed $id): bool
    {
        /** @var mixed $key */
        $key = $row[$relation->foreignKey] ?? null;

        return $key !== null
            && self::same($key, $id)
            && (!$relation->polymorphic || self::same($row[(string) $relation->morphType] ?? null, $this->typeOf($giver, $relation)));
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
     * @param array<string, array{Entity|null, RelationMetadata}> $givers by key column
     * @param array<string, mixed>|null $row
     * @return array<string, Entity> those that have no id yet, by key column
     */
    private function write(Entity $entity, array $givers, ?array $row): array
    {
        $awaited = [];
        foreach ($givers as $name => [$giver, $relation]) {
            $key = $this->keyOf($giver, $relation);
            if ($giver !== null && $key !== null) {
                $this->noteGiven(entity: $entity, side: [$giver, $relation], key: $key[$name], was: $row[$name] ?? null);
            }
            if ($giver !== null && $key === null && $this->awaitsId(entity: $entity, giver: $giver, relation: $relation)) {
                $awaited[$name] = $giver;
            }
            /** @var mixed $value */
            foreach ($key ?? [] as $column => $value) {
                $this->writeColumn(entity: $entity, column: $column, value: $value);
            }
        }

        return $awaited;
    }

    /**
     * Notes that the key is set for the row that its giver has now. Where it $was the same number for a former row, the
     * entity's own row has to be given it again. A polymorphic key is no foreign key to the database, which leaves that
     * alone.
     *
     * @param array{Entity, RelationMetadata} $side the giver, and its relation to the entity
     */
    private function noteGiven(Entity $entity, array $side, mixed $key, mixed $was): void
    {
        [$giver, $relation] = $side;
        $column = $relation->foreignKey;
        if (!$relation->polymorphic && $this->isOlder(entity: $entity, column: $column, giver: $giver) && self::same($was, $key)) {
            $this->again[spl_object_id($entity)][$column] = true;
        }
        $this->noteKeys($entity, [$column]);
    }

    /** Whether the key in the row was set, and the row inserted with it, before $giver got the row that it has, or gets now. */
    private function isOlder(Entity $entity, string $column, Entity $giver): bool
    {
        return $this->ids->flush > 0 && $this->ids->rowSince($giver) > max($this->keySince($entity, $column), $this->ids->rowSince($entity));
    }

    /** The flush in which the key was set, or was seen to name a row; 0 when that was before the first removal. */
    private function keySince(Entity $entity, string $column): int
    {
        $known = $this->notesOn($entity);

        return $known[$column] ?? $known[''] ?? 0;
    }

    /** @return array<string, int> what $setIn has of the entity */
    private function notesOn(Entity $entity): array
    {
        $known = $this->setIn[$entity] ?? null;

        return $known ?? [];
    }

    /** @param list<array{Entity|null, RelationMetadata, bool}> $references one whose key could not be written yet stays a change */
    private function noteReferences(Entity $entity, array $references): void
    {
        foreach ($references as [$target, $relation]) {
            if ($target === null || $this->names(entity: $entity, giver: $target, relation: $relation) === true) {
                $this->trackReference($entity, $relation->propertyName);
            }
        }
    }

    /**
     * Notes the parents that hold the entity, for each key that does not name them all. What was noted of a key that
     * waits for an id stays: the sync after the insert has to find the same changes.
     *
     * @param array<string, Entity> $awaited by key column
     * @param array<string, mixed>|null $row
     */
    private function noteParents(Entity $entity, array $awaited, ?array $row): void
    {
        $contested = $this->contested[$entity] ?? null;
        $noted     = array_values(array_filter($contested ?? [], static fn(array $held): bool => isset($awaited[$held[0]])));
        foreach ($this->holdersOf($entity) as [$parent, $relation]) {
            if (!isset($awaited[$relation->foreignKey])) {
                $noted[] = [$relation->foreignKey, \WeakReference::create($parent), $this->namesRow(entity: $entity, giver: $parent, relation: $relation, row: $row) === true];
            }
        }

        $columns = array_column(array_filter($noted, static fn(array $held): bool => !$held[2]), 0);
        $noted   = array_values(array_filter($noted, static fn(array $held): bool => in_array(needle: $held[0], haystack: $columns, strict: true)));

        unset($this->contested[$entity]);
        if ($noted !== []) {
            $this->contested[$entity] = $noted;
        }
    }

    // ── Ids and columns ──────────────────────────────────────────────────

    /**
     * Whether the key of the entity names the row that $giver has, and not a former one with the same id, as a key may
     * that is still the one in the row; null while the giver's id is not known.
     *
     * @param array<string, mixed>|null $row
     */
    private function namesRow(Entity $entity, Entity $giver, RelationMetadata $relation, ?array $row): ?bool
    {
        $names = $this->names(entity: $entity, giver: $giver, relation: $relation);

        return $names === true && $this->isOlder(entity: $entity, column: $relation->foreignKey, giver: $giver)
            ? $this->keyChanged(entity: $entity, relation: $relation, row: $row ?? [])
            : $names;
    }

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

    /** What a key takes from $giver; null when it has none yet, or a composite id. */
    private function idOf(Entity $giver, RelationMetadata $relation): mixed
    {
        $meta  = $this->metadata->get($giver::class);
        $owner = self::ownerKey($meta, $relation);

        return $owner === $meta->idColumn->columnName ? $this->ids->idOf($giver) : $this->valueOf($giver, $owner);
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

    /** $value into the property of $entity mapped to $column, when there is one and it holds another: a readonly one takes the first only. */
    private function writeColumn(Entity $entity, string $column, mixed $value): void
    {
        $name = $this->metadata->get($entity::class)->propertyForColumn($column);
        if ($name === null || self::same($this->valueOf($entity, $column), $value)) {
            return;
        }
        $property = new \ReflectionProperty($entity, $name);
        if ($property->isReadOnly() && $property->isInitialized($entity)) {
            throw PropertyNotWritableException::withForeignKey(class: $entity::class, property: $name);
        }
        $property->setValue($entity, $value);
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

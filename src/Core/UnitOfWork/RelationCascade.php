<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Exception\CyclicDependencyException;
use KaririCode\ORM\Exception\NewEntityNotPersistedException;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Mapping\RelationMetadata;
use KaririCode\ORM\Core\Relation\LazyCollection;

// ── RelationCascade ──────────────────────────────────────────────────

/**
 * What #[Relation(cascade)] and the object references mean for a flush:
 * which related entities persist() and remove() reach, the foreign keys an
 * entity takes from them, and the order the inserts must run in.
 *
 * A cascaded persist reaches the related entities held in memory (a ghost
 * not yet read and a LazyCollection not yet used hold none); a cascaded
 * remove loads them (Doctrine fetches cascaded collections too), and leaves
 * a child that went to another parent, which the collection still holds. A
 * child reached through a has_many or has_one takes its parent's id as
 * foreign key, and an entity takes the id of the entity its belongs_to
 * holds, so the FK follows the reference; a polymorphic relation writes the
 * type too (the MorphMap's alias, or morphClass for a parent). ForeignKeySync
 * has the rules. commitOrder() puts every insert after the inserts whose ids
 * it needs.
 *
 * A removed entity that a relation still holds is no new entity of it, and
 * is not inserted again. A relation brings it back by gaining it after the
 * flush that removed it; and persist() of an entity without a row, by
 * holding it. An entity that comes back gains nothing that it held already:
 * what went to another parent meanwhile stays there.
 *
 * Preconditions: the unit of work calls it with entities of mapped classes;
 * a foreign key is written to the property mapped to the relation's
 * foreignKey column, when there is one.
 *
 * Thread-safety: keeps the parents of each cascaded child until forget(),
 * and what its keys were taken from and which removed entities its relations
 * still hold for as long as it lives; one per unit of work.
 *
 * Side effects: writes foreign-key properties; a cascaded remove may read
 * a relation.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Attribute\Relation;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
 *
 * #[Entity(table: 'customers')]
 * final class Customer implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public int $customerId;
 *     #[Relation(type: Relation::BELONGS_TO, targetEntity: Customer::class, cascade: ['persist'])]
 *     public Customer $customer;
 * }
 *
 * $order = new Order();
 * $order->customer = new Customer();
 * $order->customer->id = 3;
 * $reached = [];
 *
 * $cascade = new RelationCascade(new MetadataRegistry(new AttributeReader()));
 * $cascade->persistFrom($order, fn () => true, function (EntityContract $e) use (&$reached) {
 *     $reached[] = $e;
 * });
 * $cascade->syncForeignKeys($order);
 *
 * assert($reached === [$order->customer] && $order->customerId === 3);
 * ```
 *
 * References: ADR-018; SPEC-001 §8.4, §8.5; Doctrine ORM 3.7, Working with
 * Associations (transitive persistence and cascade operations).
 *
 * @api
 */
final class RelationCascade
{
    /** @internal for the unit of work */
    public readonly IdHistory $ids;

    /** @internal for the unit of work */
    public readonly ForeignKeySync $keys;

    /**
     * Holder → relation property → what it has held since before a flush removed one of the two, and whether the
     * relation inserts it when it is new.
     *
     * @var \WeakMap<Entity, array<string, \WeakMap<Entity, bool>>>
     */
    private \WeakMap $leftovers;

    public function __construct(
        private readonly MetadataRegistry $metadata,
        ReadonlyHydrator $hydrator = new ReadonlyHydrator(new TypeRegistry()),
        IdentityMap $identityMap = new IdentityMap(),
    ) {
        /** @var \WeakMap<Entity, array<string, \WeakMap<Entity, bool>>> $leftovers */
        $leftovers = new \WeakMap();

        $this->leftovers = $leftovers;
        $this->ids       = new IdHistory(metadata: $metadata, hydrator: $hydrator, identityMap: $identityMap);
        $this->keys      = new ForeignKeySync(metadata: $metadata, hydrator: $hydrator, ids: $this->ids);
    }

    /**
     * Follows cascade persist from $entity: $persist runs for each related
     * entity $isNew says is new, unless it was removed while the relation held
     * it; a has_many or has_one child records its parent for its foreign key.
     *
     * @param \Closure(Entity): bool $isNew
     * @param \Closure(Entity): void $persist
     */
    public function persistFrom(Entity $entity, \Closure $isNew, \Closure $persist): void
    {
        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (!in_array(needle: 'persist', haystack: $relMeta->cascade, strict: true)) {
                continue;
            }
            $left = $this->leftIn($entity, $relMeta->propertyName);
            foreach ($this->related(entity: $entity, relMeta: $relMeta, load: false) as $related) {
                if (self::holdsForeignKeyOfParent($relMeta)) {
                    $this->keys->hold(child: $related, parent: $entity, relation: $relMeta, before: isset($left[$related]));
                }
                if (self::inserts($left, $related) && $isNew($related)) {
                    $persist($related);
                }
            }
        }
    }

    /**
     * A new entity reachable only through a relation that does not cascade
     * persist would be lost, its foreign key unset: Doctrine refuses that
     * flush, and so does this (NewEntityNotPersistedException). One that was
     * removed is not lost.
     *
     * @param \Closure(Entity): bool $isNew true for an entity neither tracked nor given an id
     */
    public function assertNothingNewIsLeftBehind(Entity $entity, \Closure $isNew): void
    {
        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (in_array(needle: 'persist', haystack: $relMeta->cascade, strict: true)) {
                continue;
            }
            $left = $this->leftIn($entity, $relMeta->propertyName);
            foreach ($this->related(entity: $entity, relMeta: $relMeta, load: false) as $related) {
                if (self::inserts($left, $related) && $isNew($related)) {
                    throw NewEntityNotPersistedException::at(class: $entity::class, property: $relMeta->propertyName);
                }
            }
        }
    }

    /**
     * Follows cascade remove from $entity: $remove runs for each related
     * entity, loaded first when the relation is lazy. With $rowOf, it does not
     * run for a child that went to another parent.
     *
     * @param \Closure(Entity): void $remove
     * @param (\Closure(Entity): (array<string, mixed>|null))|null $rowOf the row of an entity, as last read or written; null for none
     */
    public function removeFrom(Entity $entity, \Closure $remove, ?\Closure $rowOf = null): void
    {
        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (in_array(needle: 'remove', haystack: $relMeta->cascade, strict: true)) {
                $held = $this->related(entity: $entity, relMeta: $relMeta, load: true);
                array_map($remove, $rowOf === null ? $held : $this->own(holder: $entity, property: $relMeta->propertyName, held: $held, rowOf: $rowOf));
            }
        }
    }

    /**
     * What a removal of $holder reaches of $held, which one of its properties
     * holds: all but the children of a has_many or has_one that went to another
     * parent. A collection that was read before they did holds them still.
     *
     * @param list<Entity> $held
     * @param \Closure(Entity): (array<string, mixed>|null) $rowOf the row of an entity, as last read or written; null for none
     * @return list<Entity>
     *
     * @internal for the unit of work
     */
    public function own(Entity $holder, string $property, array $held, \Closure $rowOf): array
    {
        $relMeta = array_column(array: $this->metadata->get($holder::class)->relations, column_key: null, index_key: 'propertyName')[$property] ?? null;
        if ($relMeta === null || !self::holdsForeignKeyOfParent($relMeta)) {
            return $held;
        }
        $left = $this->leftIn($holder, $property);

        return array_values(array_filter(
            $held,
            fn(Entity $child): bool => $this->keys->isParent(child: $child, holder: [$holder, $relMeta, isset($left[$child])], row: $rowOf($child)),
        ));
    }

    /**
     * Forgets, as a flush begins, which parents hold what, because persistFrom()
     * says it again. A parent whose row the flush deletes is asked no more: it
     * gives its key to the new entities that were persisted through it, if it
     * holds them still, and the database decides what becomes of those.
     *
     * @param array<int, Entity> $new keyed by spl_object_id
     * @param \Closure(Entity): bool $isDeleted whether the flush deletes the row of a parent
     *
     * @internal for the unit of work
     */
    public function forgetParents(array $new, \Closure $isDeleted): void
    {
        $this->keys->forget(
            fn(Entity $child, Entity $parent, RelationMetadata $relMeta): bool => isset($new[spl_object_id($child)])
                && $isDeleted($parent)
                && in_array(needle: $child, haystack: $this->related(entity: $parent, relMeta: $relMeta, load: false), strict: true),
        );
    }

    /**
     * Forgets, as a flush begins, what leaveBehind() noted of the relations and
     * they have let go since, also those of an entity that is away: what a
     * relation gains after that is as new to it.
     *
     * @internal for the unit of work
     */
    public function forgetLetGo(): void
    {
        foreach ($this->leftovers as $holder => $leftovers) {
            foreach ($this->metadata->get($holder::class)->relations as $relMeta) {
                $noted = $leftovers[$relMeta->propertyName] ?? null;
                if ($noted !== null && count($noted) > 0) {
                    self::keepOnly($noted, $this->related(entity: $holder, relMeta: $relMeta, load: false));
                }
            }
        }
    }

    /**
     * @param \WeakMap<Entity, bool> $noted
     * @param list<Entity> $held
     */
    private static function keepOnly(\WeakMap $noted, array $held): void
    {
        $gone = [];
        foreach ($noted as $related => $_) {
            $gone[spl_object_id($related)] = $related;
        }
        // Not as they are read: a WeakMap that loses an entry in a foreach skips the next
        foreach (array_diff_key($gone, array_flip(array_map(spl_object_id(...), $held))) as $related) {
            unset($noted[$related]);
        }
    }

    /**
     * Notes what the relations hold as the removal of $removed is flushed: that
     * they go on holding a removed entity asks for no insert of it, and the
     * children of a removed entity are no gain when it comes back.
     *
     * @param array<int, Entity> $removed keyed by spl_object_id
     * @param array<int, array<string, mixed>> $marked by the same keys, the rows of those that a soft delete left with theirs
     * @param list<Entity> $holders those that the unit of work manages; the removed ones are known
     *
     * @internal for the unit of work
     */
    public function leaveBehind(array $removed, array $marked, array $holders): void
    {
        $classes = [];
        foreach ($removed as $entity) {
            $classes[$entity::class] = $entity::class;
        }
        $reach = [];
        foreach ([...$holders, ...$this->ids->restorable()] as $holder) {
            $reach[$holder::class] ??= $this->relationsTo($holder::class, array_values($classes));
            foreach ($reach[$holder::class] as $relMeta) {
                $this->noteLeft(holder: $holder, relMeta: $relMeta, removed: $removed, all: false);
            }
        }
        foreach ($removed as $holder) {
            foreach ($this->metadata->get($holder::class)->relations as $relMeta) {
                $this->noteLeft(holder: $holder, relMeta: $relMeta, removed: $removed, all: self::holdsForeignKeyOfParent($relMeta));
            }
        }
        $this->ids->leave($removed, $marked);
    }

    /**
     * The relations of $class that can hold an entity of one of $classes; the others need not be read.
     *
     * @param class-string<Entity> $class
     * @param list<class-string<Entity>> $classes
     * @return list<RelationMetadata>
     */
    private function relationsTo(string $class, array $classes): array
    {
        return array_values(array_filter(
            $this->metadata->get($class)->relations,
            static fn(RelationMetadata $relMeta): bool => $relMeta->polymorphic
                || array_any($classes, static fn(string $removed): bool => is_a(object_or_class: $removed, class: $relMeta->targetEntity, allow_string: true)),
        ));
    }

    /**
     * Notes what a relation of $holder holds of $removed, or all that it holds.
     *
     * @param array<int, Entity> $removed keyed by spl_object_id
     */
    private function noteLeft(Entity $holder, RelationMetadata $relMeta, array $removed, bool $all): void
    {
        $held = $this->related(entity: $holder, relMeta: $relMeta, load: false);
        $left = $all ? $held : array_filter($held, static fn(Entity $related): bool => isset($removed[spl_object_id($related)]));
        if ($left !== []) {
            $this->note(holder: $holder, property: $relMeta->propertyName, left: $left, removed: $removed);
        }
    }

    /**
     * Lets the relations of $holder insert what leaveBehind() noted: an entity
     * without a row is inserted with all that it holds.
     *
     * @internal for the unit of work
     */
    public function claimAll(Entity $holder): void
    {
        foreach ($this->leftoversOf($holder) as $left) {
            foreach ($left as $related => $_) {
                $left[$related] = true;
            }
        }
    }

    /** @return array<string, \WeakMap<Entity, bool>> by relation property */
    private function leftoversOf(Entity $holder): array
    {
        $leftovers = $this->leftovers[$holder] ?? null;

        return $leftovers ?? [];
    }

    /**
     * @param array<int, Entity> $left
     * @param array<int, Entity> $removed keyed by spl_object_id
     */
    private function note(Entity $holder, string $property, array $left, array $removed): void
    {
        $leftovers = $this->leftoversOf($holder);
        /** @var \WeakMap<Entity, bool> $noted */
        $noted = $leftovers[$property] ?? new \WeakMap();
        foreach ($left as $related) {
            $noted[$related] = !isset($removed[spl_object_id($related)]) && self::inserts($noted, $related);
        }
        $leftovers[$property] = $noted;

        $this->leftovers[$holder] = $leftovers;
    }

    /**
     * Whether a relation inserts $related when it is new: not when it was removed while the relation held it.
     *
     * @param \WeakMap<Entity, bool>|null $left what leaveBehind() noted of the relation
     */
    private static function inserts(?\WeakMap $left, Entity $related): bool
    {
        return !isset($left[$related]) || $left[$related];
    }

    /** @return \WeakMap<Entity, bool>|null what leaveBehind() noted of a relation; null for nothing */
    private function leftIn(Entity $holder, string $property): ?\WeakMap
    {
        $leftovers = $this->leftoversOf($holder);

        return $leftovers[$property] ?? null;
    }

    /**
     * The related entities $entity holds in a relation property. With $load,
     * a ghost is read and a LazyCollection used; without, they count as
     * holding nothing.
     *
     * @return list<Entity>
     */
    public function related(Entity $entity, RelationMetadata $relMeta, bool $load): array
    {
        $property = new \ReflectionProperty($entity, $relMeta->propertyName);

        return $property->isInitialized($entity) ? self::entitiesIn(value: $property->getValue($entity), load: $load) : [];
    }

    /** @return list<Entity> */
    private static function entitiesIn(mixed $value, bool $load): array
    {
        if ($value instanceof LazyCollection) {
            return $load || $value->isLoaded() ? $value->toList() : [];
        }
        if ($value instanceof Entity) {
            return $load || !(new \ReflectionClass($value))->isUninitializedLazyObject($value) ? [$value] : [];
        }

        return is_iterable($value) ? array_values(array_filter(iterator_to_array($value, false), static fn(mixed $item): bool => $item instanceof Entity)) : [];
    }

    /**
     * Writes the foreign keys $entity takes from the side of its relations
     * that changed: a cascading parent, or the entity a belongs_to holds.
     * Called before the insert of a new entity; for one with a row, before
     * the dirty check and again after the inserts, whose ids it may wait for.
     *
     * @param array<string, mixed>|null $row the entity's row, as last read or written; null for a new entity
     * @return list<Entity> the entities whose id a key waits for, which their insert gives
     */
    public function syncForeignKeys(Entity $entity, ?array $row = null): array
    {
        return $this->keys->sync($entity, $row);
    }

    /**
     * The inserts with each one after the inserts whose ids it needs: its
     * cascading parent and the targets of its belongs_to. Unrelated entities
     * keep their order; a cycle fails before the first write.
     *
     * @param array<int, Entity> $inserts keyed by spl_object_id
     * @return array<int, Entity>
     */
    public function commitOrder(array $inserts): array
    {
        [$ordered, $isCyclic] = $this->order($inserts);

        return $isCyclic ? throw CyclicDependencyException::detected() : $ordered;
    }

    /**
     * @param array<int, Entity> $pending
     * @return array{array<int, Entity>, bool} each one after those that it refers to, but for a reference that closes a
     *     cycle, and whether there is one
     */
    private function order(array $pending): array
    {
        $ordered  = [];
        $visiting = [];
        $isCyclic = false;
        foreach (array_keys($pending) as $oid) {
            $isCyclic = $this->visit(oid: $oid, pending: $pending, ordered: $ordered, visiting: $visiting) || $isCyclic;
        }

        return [$ordered, $isCyclic];
    }

    /**
     * A recursive closure capturing itself would retain the flushed graph
     * until a GC cycle, even after the session has been reset.
     *
     * @param array<int, Entity> $pending
     * @param array<int, Entity> $ordered
     * @param array<int, true> $visiting
     * @return bool whether a reference closes a cycle
     */
    private function visit(int $oid, array $pending, array &$ordered, array &$visiting): bool
    {
        if (isset($visiting[$oid]) || isset($ordered[$oid])) {
            return isset($visiting[$oid]);
        }
        $visiting[$oid] = true;
        $isCyclic       = false;
        foreach ($this->dependencies($pending[$oid]) as $dependency) {
            if (isset($pending[$dependency])) {
                $isCyclic = $this->visit(oid: $dependency, pending: $pending, ordered: $ordered, visiting: $visiting) || $isCyclic;
            }
        }
        unset($visiting[$oid]);
        $ordered[$oid] = $pending[$oid];

        return $isCyclic;
    }

    /**
     * The updates in commitOrder(). Every row exists, so that of two which refer
     * to each other either may be the first.
     *
     * @param array<int, Entity> $updates keyed by spl_object_id
     * @return array<int, Entity>
     */
    public function updateOrder(array $updates): array
    {
        return $this->order($updates)[0];
    }

    /**
     * The removals with each one before those that it refers to. Whether the
     * rows of a cycle can go, one of which refers to itself is, the database
     * decides.
     *
     * @param array<int, Entity> $deletes
     * @return array<int, Entity>
     */
    public function removalOrder(array $deletes): array
    {
        foreach ($deletes as $parent) {
            foreach ($this->metadata->get($parent::class)->relations as $relation) {
                if (!self::holdsForeignKeyOfParent($relation)) {
                    continue;
                }
                foreach ($this->related(entity: $parent, relMeta: $relation, load: false) as $child) {
                    $this->keys->hold(child: $child, parent: $parent, relation: $relation);
                }
            }
        }

        return array_reverse($this->order(array_reverse($deletes, true))[0], true);
    }

    /** Forgets the cascading parents and the inserts of the flush; the unit of work calls it as that ends, also with nothing to write. */
    public function forget(): void
    {
        $this->keys->forget();
        $this->ids->expect([]);
    }

    // ── Private ──────────────────────────────────────────────────────────

    /** @return list<int> the spl_object_ids of the entities $entity needs inserted first, also of ghosts, which are not read for it */
    private function dependencies(Entity $entity): array
    {
        $needs = array_map(spl_object_id(...), $this->keys->parentsOf($entity));
        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (self::isBelongsTo($relMeta)) {
                array_push($needs, ...array_map(spl_object_id(...), $this->related(entity: $entity, relMeta: $relMeta, load: true)));
            }
        }

        return $needs;
    }

    /** A has_many or has_one: the foreign key is on the child, the entity reached. */
    private static function holdsForeignKeyOfParent(RelationMetadata $relMeta): bool
    {
        return in_array(needle: $relMeta->type, haystack: [Relation::HAS_MANY, 'hasMany', Relation::HAS_ONE, 'hasOne'], strict: true);
    }

    private static function isBelongsTo(RelationMetadata $relMeta): bool
    {
        return in_array(needle: $relMeta->type, haystack: [Relation::BELONGS_TO, 'belongsTo'], strict: true);
    }
}

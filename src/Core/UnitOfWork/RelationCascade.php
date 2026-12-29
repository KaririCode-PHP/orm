<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Exception\CyclicDependencyException;
use KaririCode\ORM\Exception\NewEntityNotPersistedException;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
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
 * remove loads them (Doctrine fetches cascaded collections too). A child
 * reached through a has_many or has_one takes its parent's id as foreign
 * key, and an entity takes the id of the entity its belongs_to holds, so
 * the FK follows the reference; a polymorphic relation writes the type too
 * (the MorphMap's alias, or morphClass for a parent). commitOrder() puts
 * every insert after the inserts whose ids it needs.
 *
 * Preconditions: the unit of work calls it with entities of mapped classes;
 * a foreign key is written to the property mapped to the relation's
 * foreignKey column, when there is one.
 *
 * Thread-safety: keeps the parent of each cascaded child until forget();
 * one per unit of work.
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
 * References: ADR-018; SPEC-001 §8.4; Doctrine ORM 3.7, Working with
 * Associations (transitive persistence and cascade operations).
 *
 * @api
 */
final class RelationCascade
{
    /** @var array<int, array{Entity, RelationMetadata}> child spl_object_id → the parent that cascaded to it */
    private array $parents = [];

    public function __construct(private readonly MetadataRegistry $metadata) {}

    /**
     * Follows cascade persist from $entity: $persist runs for each related
     * entity $isNew says is new; a has_many or has_one child records its
     * parent for its foreign key.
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
            foreach ($this->related(entity: $entity, relMeta: $relMeta, load: false) as $related) {
                if (self::holdsForeignKeyOfParent($relMeta)) {
                    $this->parents[spl_object_id($related)] = [$entity, $relMeta];
                }
                if ($isNew($related)) {
                    $persist($related);
                }
            }
        }
    }

    /**
     * A new entity reachable only through a relation that does not cascade
     * persist would be lost, its foreign key unset: Doctrine refuses that
     * flush, and so does this (NewEntityNotPersistedException).
     *
     * @param \Closure(Entity): bool $isNew true for an entity neither tracked nor given an id
     */
    public function assertNothingNewIsLeftBehind(Entity $entity, \Closure $isNew): void
    {
        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (in_array(needle: 'persist', haystack: $relMeta->cascade, strict: true)) {
                continue;
            }
            foreach ($this->related(entity: $entity, relMeta: $relMeta, load: false) as $related) {
                if ($isNew($related)) {
                    throw NewEntityNotPersistedException::at(class: $entity::class, property: $relMeta->propertyName);
                }
            }
        }
    }

    /**
     * Follows cascade remove from $entity: $remove runs for each related
     * entity, loaded first when the relation is lazy.
     *
     * @param \Closure(Entity): void $remove
     */
    public function removeFrom(Entity $entity, \Closure $remove): void
    {
        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (in_array(needle: 'remove', haystack: $relMeta->cascade, strict: true)) {
                array_map($remove, $this->related(entity: $entity, relMeta: $relMeta, load: true));
            }
        }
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
     * Writes the foreign keys $entity takes from its references: its
     * cascading parent's id, and the id held by each belongs_to. A reference
     * whose id is not known yet (a ghost not read, an identity not inserted)
     * leaves the key as it is.
     */
    public function syncForeignKeys(Entity $entity): void
    {
        $parent = $this->parents[spl_object_id($entity)] ?? null;
        if ($parent !== null) {
            [$from, $relMeta] = $parent;
            $this->writeForeignKey(entity: $entity, column: $relMeta->foreignKey, from: $from);
            if ($relMeta->polymorphic) {
                $this->writeColumn(entity: $entity, column: (string) $relMeta->morphType, value: $relMeta->morphClass ?? $this->metadata->morphMap->aliasOf($from::class));
            }
        }

        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (!self::isBelongsTo($relMeta)) {
                continue;
            }
            foreach ($this->related(entity: $entity, relMeta: $relMeta, load: false) as $target) {
                $this->writeForeignKey(entity: $entity, column: $relMeta->foreignKey, from: $target);
                if ($relMeta->polymorphic) {
                    // The type follows the reference, as the key does
                    $this->writeColumn(entity: $entity, column: (string) $relMeta->morphType, value: $this->metadata->morphMap->aliasOf($target::class));
                }
            }
        }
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
        $ordered  = [];
        $visiting = [];
        foreach (array_keys($inserts) as $oid) {
            $this->visit(oid: $oid, pending: $inserts, ordered: $ordered, visiting: $visiting);
        }

        return $ordered;
    }

    /**
     * A recursive closure capturing itself would retain the flushed graph
     * until a GC cycle, even after the session has been reset.
     *
     * @param array<int, Entity> $pending
     * @param array<int, Entity> $ordered
     * @param array<int, true> $visiting
     */
    private function visit(int $oid, array $pending, array &$ordered, array &$visiting): void
    {
        if (isset($visiting[$oid])) {
            throw CyclicDependencyException::detected();
        }
        if (isset($ordered[$oid])) {
            return;
        }
        $visiting[$oid] = true;
        foreach ($this->dependencies($pending[$oid]) as $dependency) {
            if (isset($pending[$dependency])) {
                $this->visit(oid: $dependency, pending: $pending, ordered: $ordered, visiting: $visiting);
            }
        }
        unset($visiting[$oid]);
        $ordered[$oid] = $pending[$oid];
    }

    /**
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
                    $this->parents[spl_object_id($child)] = [$parent, $relation];
                }
            }
        }

        return array_reverse($this->commitOrder(array_reverse($deletes, true)), true);
    }

    /** Forgets the cascading parents; the unit of work calls it after a flush and on reset. */
    public function forget(): void
    {
        $this->parents = [];
    }

    // ── Private ──────────────────────────────────────────────────────────

    /** @return list<int> the spl_object_ids of the entities $entity needs inserted first */
    private function dependencies(Entity $entity): array
    {
        $needs  = [];
        $parent = $this->parents[spl_object_id($entity)] ?? null;
        if ($parent !== null) {
            $needs[] = spl_object_id($parent[0]);
        }

        foreach ($this->metadata->get($entity::class)->relations as $relMeta) {
            if (self::isBelongsTo($relMeta)) {
                array_push($needs, ...array_map(spl_object_id(...), $this->related(entity: $entity, relMeta: $relMeta, load: false)));
            }
        }

        return $needs;
    }

    /** $value into the property of $entity mapped to $column, when there is one. */
    private function writeColumn(Entity $entity, string $column, string $value): void
    {
        $property = $this->metadata->get($entity::class)->propertyForColumn($column);
        if ($property !== null) {
            (new \ReflectionProperty($entity, $property))->setValue($entity, $value);
        }
    }

    /** The id of $from into the property of $entity mapped to $column, when both are there. */
    private function writeForeignKey(Entity $entity, string $column, Entity $from): void
    {
        $meta     = $this->metadata->get($entity::class);
        $property = $meta->propertyForColumn($column);
        $fromId   = self::idProperty(entity: $from, meta: $this->metadata->get($from::class));
        if ($property === null || $fromId === null || !$fromId->isInitialized($from)) {
            return;
        }

        (new \ReflectionProperty($entity, $property))->setValue($entity, $fromId->getValue($from));
    }

    private static function idProperty(Entity $entity, ClassMetadata $meta): ?\ReflectionProperty
    {
        // A ghost not read yet would query for its id: its reference keeps the key it has
        if ($meta->isCompositePk() || (new \ReflectionClass($entity))->isUninitializedLazyObject($entity)) {
            return null;
        }

        return new \ReflectionProperty($entity, $meta->idColumn->propertyName);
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;

// ── IdHistory ────────────────────────────────────────────────────────

/**
 * The id that a foreign key takes from an entity, and the rows that the
 * entity had.
 *
 * An id that the database generates is none before the INSERT, whatever the
 * property holds until then: a default such as 0, or the id of the row that
 * a removed entity had. One that is persisted again gets another row, and
 * mostly another id. A key that was set while the former row was there means
 * the new one; a key that was set later means the row which the database gave
 * the same id to. So the flushes are counted from the first removal on.
 *
 * Preconditions: schedule() runs for each entity that is persisted,
 * expect() before the keys of a flush are written, insert() before each
 * INSERT, and leave() after the flush; entities are of mapped classes.
 *
 * Thread-safety: keeps the ids of an entity for as long as it lives; one per
 * RelationCascade.
 *
 * Side effects: none on the entities or the database.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\UnitOfWork\IdHistory;
 *
 * #[Entity(table: 'customers')]
 * final class Customer implements EntityContract
 * {
 *     #[Id(strategy: 'identity')] public int $id = 3;
 * }
 *
 * $ids = new IdHistory(new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));
 * $customer = new Customer();
 * $ids->leave([$customer]);      // its row was deleted
 * $ids->schedule($customer);     // it is persisted again
 * $ids->expect([spl_object_id($customer) => $customer]);
 *
 * assert($ids->idOf($customer) === null && $ids->lostRow($customer, 1) === 3);
 *
 * $ids->insert($customer);
 * $customer->id = 4;   // what its INSERT gives
 *
 * assert($ids->idOf($customer) === 4 && $ids->lostRow($customer, 1) === 3);
 * assert($ids->lostRow($customer, 2) === null && $ids->rowSince($customer) === 2, 'a key that was set since then is not that of its old row');
 * ```
 *
 * References: ADR-018; SPEC-001 §8.5.
 *
 * @phpstan-type FormerRow array{id: mixed, from: int, until: int}
 * @psalm-type FormerRow = array{id: mixed, from: int, until: int}
 *
 * @internal what ForeignKeySync and RelationCascade know of the rows
 */
final class IdHistory
{
    /** Counts the flushes since the first removal; 0 until there is one. */
    public private(set) int $flush = 0;

    /** @var \WeakMap<Entity, mixed> the ids of ghosts, known before their rows are read; of those of another session, since a key took them */
    private \WeakMap $ghostIds;

    /** @var array<int, Entity> keyed by spl_object_id, the entities that this flush inserts */
    private array $inserts = [];

    /** @var \WeakMap<Entity, bool> those that were persisted and whose INSERT has not run, be it of this flush or of a later one; false for one that was removed before it */
    private \WeakMap $scheduled;

    /**
     * The removed entities that have not come back, with the id of the row that each had, as the database has it, and
     * the flushes that inserted and removed it. The id is null for one that never got a row, and a list for one of two
     * columns; the first flush is 0 when that was before the first removal, or not by a flush.
     *
     * @var \WeakMap<Entity, FormerRow>
     */
    private \WeakMap $away;

    /**
     * Those of them that have their row still, marked as deleted, with that row as last read or written; an empty one
     * when it was never read.
     *
     * @var \WeakMap<Entity, array<string, mixed>>
     */
    private \WeakMap $marked;

    /** @var \WeakMap<Entity, list<FormerRow>> the same of each row that an entity lost before it got the one that it has */
    private \WeakMap $lost;

    /** @var \WeakMap<Entity, int> the flush that inserted the row which the entity has; only since there are removals */
    private \WeakMap $inserted;

    public function __construct(
        private readonly MetadataRegistry $metadata,
        private readonly ReadonlyHydrator $hydrator,
        private readonly IdentityMap $identityMap = new IdentityMap(),
    ) {
        /** @var \WeakMap<Entity, bool> $scheduled */
        $scheduled = new \WeakMap();
        /** @var \WeakMap<Entity, mixed> $ghostIds */
        $ghostIds = new \WeakMap();
        /** @var \WeakMap<Entity, FormerRow> $away */
        $away = new \WeakMap();
        /** @var \WeakMap<Entity, array<string, mixed>> $marked */
        $marked = new \WeakMap();
        /** @var \WeakMap<Entity, list<FormerRow>> $lost */
        $lost = new \WeakMap();
        /** @var \WeakMap<Entity, int> $inserted */
        $inserted = new \WeakMap();

        $this->scheduled = $scheduled;
        $this->ghostIds  = $ghostIds;
        $this->away      = $away;
        $this->marked    = $marked;
        $this->lost      = $lost;
        $this->inserted  = $inserted;
    }

    /** Notes the id of a ghost, for the keys of the entities that take it as reference. */
    public function trackGhost(Entity $ghost, mixed $id): void
    {
        $this->ghostIds[$ghost] = $id;
    }

    // ── The course of a flush ────────────────────────────────────────────

    /** Notes that a flush will insert $entity, this one or the next: what the database generates it has not got until then. */
    public function schedule(Entity $entity): void
    {
        $this->scheduled[$entity] = true;
    }

    /**
     * Begins a flush that inserts $inserts, or ends one with an empty list.
     *
     * @param array<int, Entity> $inserts keyed by spl_object_id
     */
    public function expect(array $inserts): void
    {
        $this->inserts = $inserts;
        $this->flush  += $this->flush === 0 ? 0 : 1;
    }

    /**
     * The INSERT of $entity follows: what asks for its id from here on does so after it.
     *
     * @return bool whether it is its first row
     */
    public function insert(Entity $entity): bool
    {
        $lost = $this->lostBy($entity);
        if ($lost !== []) {
            $this->lost[$entity] = $lost;
        }
        if ($this->flush > 0) {
            $this->inserted[$entity] = $this->flush;
        }
        unset($this->scheduled[$entity]);
        $this->back($entity);

        return array_all($lost, static fn(array $row): bool => $row['id'] === null);
    }

    /** Notes that $entity is removed before it got the row that it was to get. */
    public function discard(Entity $entity): void
    {
        if (isset($this->scheduled[$entity])) {
            $this->scheduled[$entity] = false;
        }
        $this->away[$entity] = $this->awayOf($entity) ?? ['id' => null, 'from' => $this->flush, 'until' => $this->flush];
    }

    /**
     * Notes the entities whose removal was flushed. Those with a row in $marked have it still, with the mark of a soft
     * delete; one that had no row any more lost it in the flush that deleted it, not in this one.
     *
     * @param array<int, Entity> $removed
     * @param array<int, array<string, mixed>> $marked by the keys of $removed
     */
    public function leave(array $removed, array $marked = []): void
    {
        $this->flush = max(1, $this->flush);
        foreach ($removed as $key => $entity) {
            if (!$this->hasNoRow($entity)) {
                $inserted = $this->inserted[$entity] ?? null;
                $this->away[$entity] = ['id' => $this->rowIdOf($entity), 'from' => $inserted ?? 0, 'until' => $this->flush];
            }
            unset($this->marked[$entity]);
            if (isset($marked[$key])) {
                $this->marked[$entity] = $marked[$key];
            }
        }
    }

    /** Notes that $entity is not removed, or not any more. */
    public function back(Entity $entity): void
    {
        unset($this->away[$entity], $this->marked[$entity]);
    }

    // ── What is known of an entity ───────────────────────────────────────

    /**
     * The id that a key takes; null for none yet, or one of two columns. A ghost is read for it only if another session
     * made it. Where the database generates the id, 0 is a default, unless the entity was read with that.
     */
    public function idOf(Entity $entity): mixed
    {
        $meta        = $this->metadata->get($entity::class);
        $isGenerated = $meta->idColumn->idStrategy === 'identity';
        if ($meta->isCompositePk() || ($isGenerated && isset($this->scheduled[$entity]))) {
            return null;
        }
        $isGhost = (new \ReflectionClass($entity))->isUninitializedLazyObject($entity);
        if ($isGhost && isset($this->ghostIds[$entity])) {
            return $this->ghostIds[$entity];
        }
        $property = new \ReflectionProperty($entity, $meta->idColumn->propertyName);
        /** @var mixed $id */
        $id = $property->isInitialized($entity) ? $property->getValue($entity) : null;
        if ($isGhost) {
            $this->trackGhost($entity, $id);
        }

        return $isGenerated && $this->isDefault($entity, $id) ? null : $id;
    }

    /** Whether the entity was the ghost of a row, in whichever session, and has it still: no relation is to insert it. */
    public function isReference(Entity $entity): bool
    {
        return isset($this->ghostIds[$entity]) && !$this->hasNoRow($entity);
    }

    /** Whether this flush inserts the entity. */
    public function isInsert(Entity $entity): bool
    {
        return isset($this->inserts[spl_object_id($entity)]);
    }

    /** The flush that inserted the row which $entity has, or gets now; 0 when that was before the first removal, or not by a flush. */
    public function rowSince(Entity $entity): int
    {
        $inserted = $this->inserted[$entity] ?? null;

        return $this->isInsert($entity) ? $this->flush : $inserted ?? 0;
    }

    /**
     * The id, as the database has it, of the row that $entity had in $flush, when it has lost that one and has another,
     * or gets one in this flush; null for none. It had no two at a time.
     */
    public function lostRow(Entity $entity, int $flush): mixed
    {
        $lost = $this->lost[$entity] ?? null;
        foreach ($this->awaitsInsert($entity) ? $this->lostBy($entity) : $lost ?? [] as $row) {
            if ($row['from'] <= $flush && $flush <= $row['until']) {
                return $row['id'];
            }
        }

        return null;
    }

    /** Whether a removal left the entity without a row: a flush deleted that, or the entity had not got one. */
    public function hasNoRow(Entity $entity): bool
    {
        return isset($this->away[$entity]) && !isset($this->marked[$entity]);
    }

    /** Whether it has no row and waits for none, be it of this flush or of a later one. */
    public function isGone(Entity $entity): bool
    {
        return $this->hasNoRow($entity) && !($this->scheduled[$entity] ?? false);
    }

    /** Whether it has none after this flush either, so that no key may name it. */
    public function staysAway(Entity $entity): bool
    {
        return $this->hasNoRow($entity) && !$this->isInsert($entity);
    }

    /** @return array<string, mixed>|null the row that a soft delete left $entity, empty when it was never read; null for none */
    public function markedRow(Entity $entity): ?array
    {
        return $this->marked[$entity] ?? null;
    }

    /** @return list<Entity> the removed entities that restore() can bring back with what they hold */
    public function restorable(): array
    {
        $restorable = [];
        foreach ($this->marked as $entity => $_) {
            $restorable[] = $entity;
        }

        return $restorable;
    }

    /** Whether the id is what the property holds before the database gives one, and not that of the row which the entity was read from. */
    private function isDefault(Entity $entity, mixed $id): bool
    {
        return in_array(needle: $id, haystack: [0, ''], strict: true) && $this->identityMap->get($this->metadata->get($entity::class)->identityClass(), $id) !== $entity;
    }

    /** The id of the row of $entity as the database has it: what a key in a row is compared with. */
    private function rowIdOf(Entity $entity): mixed
    {
        $meta = $this->metadata->get($entity::class);

        return $meta->extractIdentity($this->hydrator->extract($meta, $entity));
    }

    /** @return list<FormerRow> what $lost has of the entity, and the row without which it is away */
    private function lostBy(Entity $entity): array
    {
        $lost = $this->lost[$entity] ?? null;
        $away = $this->awayOf($entity);

        return [...$lost ?? [], ...($away === null ? [] : [$away])];
    }

    /** @return FormerRow|null what $away has of the entity */
    private function awayOf(Entity $entity): ?array
    {
        return $this->away[$entity] ?? null;
    }

    /** Whether this flush inserts the entity, and has not yet. */
    private function awaitsInsert(Entity $entity): bool
    {
        return $this->isInsert($entity) && isset($this->scheduled[$entity]);
    }
}

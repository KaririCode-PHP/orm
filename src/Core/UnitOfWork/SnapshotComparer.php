<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\ValueObjectComparator;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;

// ── SnapshotComparer ─────────────────────────────────────────────────

/**
 * Detects what changed in an entity since its snapshot: the extracted
 * database values at load or last flush, compared with the current ones.
 *
 * Updatable, non-generated columns are compared with === or, when the
 * column names one, a ValueObjectComparator, instantiated once per class
 * per compare() call; embedded columns with ===. Values are compared as
 * extracted for the database, so a rebuilt equal object is not a change.
 *
 * Preconditions: the snapshot comes from snapshot() (or the hydrator's
 * extract()) for the same entity class.
 *
 * Thread-safety: stateless between calls.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 7;
 *     #[Column] public string $status = 'open';
 * }
 *
 * $comparer = new SnapshotComparer(new ReadonlyHydrator(new TypeRegistry()));
 * $metadata = (new AttributeReader())->read(Order::class);
 * $order = new Order();
 * $snapshot = $comparer->snapshot($metadata, $order);
 * $order->status = 'shipped';
 *
 * $changes = $comparer->compare(metadata: $metadata, entity: $order, snapshot: $snapshot);
 *
 * assert($changes->all() === ['status' => ['open', 'shipped']]);
 * ```
 *
 * References: SPEC-001 §4.2.
 *
 * @api
 */
final class SnapshotComparer
{
    public function __construct(private readonly ReadonlyHydrator $hydrator) {}

    /**
     * Takes a snapshot of the entity's current DB-mapped state.
     *
     * @return array<string, mixed>
     */
    public function snapshot(ClassMetadata $metadata, Entity $entity): array
    {
        return $this->hydrator->extract($metadata, $entity);
    }

    /**
     * Compares the current entity state against a previously stored snapshot.
     *
     * Returns a ChangeSet with only the columns that differ: the updatable,
     * non-generated columns and the columns of embedded objects.
     *
     * @param array<string, mixed> $snapshot
     */
    public function compare(
        ClassMetadata $metadata,
        Entity $entity,
        array $snapshot,
    ): ChangeSet {
        $current     = $this->hydrator->extract($metadata, $entity);
        $changes     = [];
        $comparatorCache = [];

        foreach ($metadata->updatableColumns() as $col) {
            $colName = $col->columnName;
            $pair    = [$snapshot[$colName] ?? null, $current[$colName] ?? null];

            if (!self::unchanged(col: $col, pair: $pair, comparatorCache: $comparatorCache)) {
                $changes[$colName] = $pair;
            }
        }

        // Embedded objects extract to scalar DB values, compared by identity
        foreach ($this->hydrator->embeddedColumnNames($metadata) as $colName) {
            $pair = [$snapshot[$colName] ?? null, $current[$colName] ?? null];
            if ($pair[0] !== $pair[1]) {
                $changes[$colName] = $pair;
            }
        }

        return new ChangeSet($changes);
    }

    /**
     * Whether the original and current values are equal: by the column's
     * ValueObjectComparator when it has one (instantiated once per class per
     * compare() call), by identity otherwise.
     *
     * @param array{mixed, mixed}                         $pair            original, current
     * @param array<string, ValueObjectComparator>        $comparatorCache
     */
    private static function unchanged(ColumnMetadata $col, array $pair, array &$comparatorCache): bool
    {
        if ($col->comparator === null) {
            return $pair[0] === $pair[1];
        }

        $comparatorCache[$col->comparator] ??= new ($col->comparator)();

        return $comparatorCache[$col->comparator]->equal($pair[0], $pair[1]);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\UnitOfWork;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\ValueObjectComparator;
use KaririCode\ORM\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── SnapshotComparer ─────────────────────────────────────────────────

/**
 * Detects which columns changed between a stored snapshot and the current
 * entity state.
 *
 * For columns with a #[Column(comparator: ...)] the ValueObjectComparator is
 * instantiated and used instead of strict PHP ===. This resolves the VO
 * reference-equality false-positive problem: a new Money(100, 'BRL') created
 * from the same data would otherwise appear "changed" because PHP identity
 * differs — generating a spurious UPDATE (ADR-ORM-020 §2).
 *
 * Comparator instances are cached within a single compare() call by class name
 * to avoid repeated instantiation over large entity sets.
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
     * Returns a ChangeSet with only the columns that differ. Only updatable,
     * non-generated columns are included in the comparison.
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
        /** @var array<string, ValueObjectComparator> $comparatorCache */
        $comparatorCache = [];

        foreach ($metadata->updatableColumns() as $col) {
            $colName = $col->columnName;
            $orig    = $snapshot[$colName] ?? null;
            $curr    = $current[$colName] ?? null;

            if ($col->comparator !== null) {
                // Instantiate comparator once per class per compare() call
                if (!isset($comparatorCache[$col->comparator])) {
                    $comparatorCache[$col->comparator] = new ($col->comparator)();
                }
                if ($comparatorCache[$col->comparator]->equal($orig, $curr)) {
                    continue;
                }
            } elseif ($orig === $curr) {
                continue;
            }

            $changes[$colName] = [$orig, $curr];
        }

        return new ChangeSet($changes);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── ValueObjectComparator ────────────────────────────────────────────

/**
 * Custom equality strategy for Value Object properties in dirty detection.
 *
 * By default SnapshotComparer uses strict PHP equality (===) for each column.
 * For Value Objects serialized to the same scalar, a new VO instance created
 * from identical data would be seen as "changed" because PHP identity differs.
 *
 * Registering a comparator on #[Column(comparator: MoneyComparator::class)]
 * tells SnapshotComparer to delegate equality to the comparator instead of ===.
 *
 * This resolves the dirty-detection VO problem documented in Doctrine Discussion
 * #12193: "value objects cannot be compared by equality".
 *
 * Example:
 *
 *   final class MoneyComparator implements ValueObjectComparator
 *   {
 *       public function equal(mixed $a, mixed $b): bool
 *       {
 *           if (!$a instanceof Money || !$b instanceof Money) return $a === $b;
 *           return $a->amount === $b->amount && $a->currency === $b->currency;
 *       }
 *   }
 *
 *   #[Column(type: 'json', comparator: MoneyComparator::class)]
 *   public Money $price;
 *
 * ADR-ORM-020 §2: Comparators are instantiated once per SnapshotComparer call
 * via new $class() — they must be stateless.
 */
interface ValueObjectComparator
{
    /**
     * Returns true when $a and $b represent the same value and no UPDATE
     * should be emitted for this column.
     */
    public function equal(mixed $a, mixed $b): bool;
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── ValueObjectComparator ────────────────────────────────────────────

/**
 * Equality for the values of one column in dirty detection, in place of
 * ===, so an equal value object rebuilt from the same data is not a change.
 *
 * SnapshotComparer instantiates the class named by #[Column(comparator:)]
 * with no arguments, once per compare() call, and passes it the snapshot
 * value and the current value (both as extracted for the database).
 *
 * Preconditions: stateless, with a constructor without required
 * arguments; equal() also handles null and unexpected types.
 *
 * Thread-safety: stateless by contract.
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
 * use KaririCode\ORM\Contract\ValueObjectComparator;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
 *
 * final class CaseInsensitive implements ValueObjectComparator
 * {
 *     public function equal(mixed $a, mixed $b): bool
 *     {
 *         return is_string($a) && is_string($b) ? strcasecmp($a, $b) === 0 : $a === $b;
 *     }
 * }
 * #[Entity(table: 'users')]
 * final class User implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     #[Column(comparator: CaseInsensitive::class)] public string $email = 'ANA@EXAMPLE.COM';
 * }
 *
 * $comparer = new SnapshotComparer(new ReadonlyHydrator(new TypeRegistry()));
 * $changes = $comparer->compare(
 *     metadata: (new AttributeReader())->read(User::class),
 *     entity: new User(),
 *     snapshot: ['id' => 1, 'email' => 'ana@example.com'],
 * );
 *
 * assert($changes->isEmpty());
 * ```
 *
 * References: SPEC-001 §4.2.
 *
 * @api
 */
interface ValueObjectComparator
{
    /**
     * Returns true when $a and $b represent the same value and no UPDATE
     * should be emitted for this column.
     */
    public function equal(mixed $a, mixed $b): bool;
}

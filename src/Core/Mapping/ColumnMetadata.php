<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

// ── ColumnMetadata ───────────────────────────────────────────────────

/**
 * One mapped column: property and column names, type key, and the flags
 * that decide which statements write it.
 *
 * An id column carries its strategy ('assigned', 'identity', 'sequence'),
 * the sequence name (for identity, the one lastInsertId() needs; for
 * sequence, an explicit name or null for the default) and, for sequence,
 * how many ids one nextval() hands out. comparator names the
 * ValueObjectComparator SnapshotComparer uses for it.
 *
 * Preconditions: built by AttributeReader.
 *
 * Thread-safety: immutable once built.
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
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'orders', schema: 'billing')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column(name: 'buyer_email')] public string $email;
 * }
 *
 * $column = (new AttributeReader())->read(Order::class)->columnForProperty('email');
 *
 * assert($column?->columnName === 'buyer_email' && $column->insertable && !$column->isId);
 * ```
 *
 * References: SPEC-001 §3.1, §4.2.
 *
 * @api
 */
final class ColumnMetadata
{
    public function __construct(
        public readonly string $propertyName,
        public readonly string $columnName,
        public readonly string $type,
        public readonly bool $nullable,
        public readonly bool $insertable,
        public readonly bool $updatable,
        public readonly bool $generated,
        public readonly bool $isId = false,
        public readonly string $idStrategy = 'assigned',
        public readonly ?string $sequenceName = null,
        /**
         * Optional class-string<ValueObjectComparator> for custom dirty detection.
         * When set, SnapshotComparer delegates equality to this comparator instead
         * of strict PHP ===. Resolves VO reference-equality dirty false-positives
         * (SPEC-001 §4.2).
         *
         * @var class-string<\KaririCode\ORM\Contract\ValueObjectComparator>|null
         */
        public readonly ?string $comparator = null,
        public readonly int $allocationSize = 1,
    ) {}
}

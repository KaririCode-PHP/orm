<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Column ───────────────────────────────────────────────────────────

/**
 * Maps a property to a column: its name, its TypeRegistry type and the
 * statements that write it.
 *
 * name defaults to the property name in snake_case; type is a TypeRegistry
 * key ('uuid', 'json', 'datetime_immutable', an enum class), inferred from
 * the property's PHP type by PropertyTypeResolver when omitted. insertable
 * and updatable leave the column out of INSERT or UPDATE; generated leaves
 * it out of both, and its value is not read back after a write (only a
 * DB-generated identity id is). comparator names a ValueObjectComparator
 * for dirty detection. On an #[Id] property it supplies the id's name and
 * type.
 *
 * Preconditions: type is registered in the TypeRegistry or is an enum
 * class; comparator has a constructor without required arguments.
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
 * #[Entity(table: 'customers')]
 * final class Customer implements EntityContract
 * {
 *     #[Id] public int $id;
 *
 *     #[Column(name: 'email_address')]
 *     public string $email;
 * }
 *
 * $column = (new AttributeReader())->read(Customer::class)->columnForProperty('email');
 *
 * assert($column?->columnName === 'email_address' && $column->type === 'string');
 * ```
 *
 * References: ADR-001, ADR-005; SPEC-001 §3.1, §4.2, §14.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Column
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $type = null,
        public readonly bool $nullable = false,
        public readonly bool $insertable = true,
        public readonly bool $updatable = true,
        public readonly bool $generated = false,
        /**
         * Optional ValueObjectComparator class for custom dirty detection.
         *
         * When set, SnapshotComparer uses this comparator instead of strict ===
         * to determine whether the column value changed. This prevents spurious
         * UPDATEs for Value Objects that are equal by value but distinct by PHP
         * identity (SPEC-001 §4.2).
         *
         * @var class-string<\KaririCode\ORM\Contract\ValueObjectComparator>|null
         */
        public readonly ?string $comparator = null,
    ) {}
}

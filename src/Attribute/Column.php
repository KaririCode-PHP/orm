<?php

declare(strict_types=1);

namespace KaririCode\ORM\Attribute;

// ── Column ───────────────────────────────────────────────────────────

/**
 * Maps a PHP property to a database column.
 *
 * type refers to the TypeRegistry key (e.g. 'uuid', 'datetime_immutable',
 * 'json', 'money'). When omitted it is inferred from the property's PHP type
 * (see Mapping\PropertyTypeResolver) — e.g. DateTimeImmutable → datetime_immutable.
 * Explicit keys:
 * 'json', 'money') — not raw SQL types. The TypeRegistry handles all
 * PHP ↔ DB conversions (ADR-ORM-005 §3).
 *
 * insertable/updatable allow read-only columns (e.g. created_at set by DB trigger).
 * generated marks columns whose value is provided by the DB after INSERT.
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
         * identity (ADR-ORM-020).
         *
         * @var class-string<\KaririCode\ORM\Contract\ValueObjectComparator>|null
         */
        public readonly ?string $comparator = null,
    ) {}
}

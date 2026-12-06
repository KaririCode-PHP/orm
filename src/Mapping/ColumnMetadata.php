<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── ColumnMetadata ───────────────────────────────────────────────────

/**
 * One mapped column: property and column names, type key, and the flags
 * that decide which statements write it.
 *
 * An id column carries its strategy ('assigned', 'identity', 'sequence')
 * and, for identity, the sequence name lastInsertId() needs. comparator
 * names the ValueObjectComparator SnapshotComparer uses for it.
 *
 * Preconditions: built by AttributeReader.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$meta->columnForProperty('email')?->columnName  // 'email_address'`
 *
 * References: SPEC-001 §3.1, §4.2.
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
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Mapping;

// ── ColumnMetadata ───────────────────────────────────────────────────

/**
 * Immutable descriptor for a single mapped column.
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
         * (ADR-ORM-020 §2).
         *
         * @var class-string<\KaririCode\ORM\Contract\ValueObjectComparator>|null
         */
        public readonly ?string $comparator = null,
    ) {}
}

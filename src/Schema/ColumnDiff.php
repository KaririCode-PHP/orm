<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema;

// ── ColumnDiff ───────────────────────────────────────────────────────

/**
 * Represents a detected change to a single column between ClassMetadata
 * and the live database schema.
 */
final class ColumnDiff
{
    public function __construct(
        public readonly string  $columnName,
        public readonly string  $changeType,  // 'add' | 'drop' | 'modify'
        public readonly ?string $fromType    = null,
        public readonly ?string $toType      = null,
        public readonly bool    $fromNullable = false,
        public readonly bool    $toNullable   = false,
        public readonly mixed   $fromDefault  = null,
        public readonly mixed   $toDefault    = null,
    ) {}

    public function isAdd(): bool
    {
        return $this->changeType === 'add';
    }
    public function isDrop(): bool
    {
        return $this->changeType === 'drop';
    }
    public function isModify(): bool
    {
        return $this->changeType === 'modify';
    }
}

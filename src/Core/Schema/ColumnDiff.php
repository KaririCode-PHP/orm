<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema;

// ── ColumnDiff ───────────────────────────────────────────────────────

/**
 * One difference between a mapped column and the live table: an add, a
 * drop or a modify, with the type and nullability on each side.
 *
 * SchemaComparator produces adds and modifies inside a TableDiff;
 * MigrationGenerator turns them into ADD COLUMN and ALTER COLUMN … TYPE, and
 * a drop a caller builds into DROP COLUMN.
 *
 * Preconditions: changeType is 'add', 'drop' or 'modify'; types are the
 * dialect's SQL types.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Schema\ColumnDiff;
 *
 * $change = new ColumnDiff('email', 'add', toType: 'VARCHAR(255)', toNullable: false);
 *
 * assert($change->isAdd() && !$change->isDrop() && !$change->isModify());
 * ```
 *
 * References: SPEC-001 §10.1.
 *
 * @api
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

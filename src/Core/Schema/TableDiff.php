<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema;

// ── TableDiff ────────────────────────────────────────────────────────

/**
 * All differences for one table: whether it is new, its column changes,
 * indexes to add or drop, the RLS statements of a new tenant table and,
 * for a new table, its primary key, identity column and id sequence.
 *
 * SchemaComparator fills every part but indexesToDrop (live objects the
 * mapping lacks are left alone); MigrationGenerator turns the whole into
 * up() and down() statements in its Dialect's DDL.
 *
 * Preconditions: indexesToAdd holds complete CREATE INDEX statements;
 * identityColumn and the sequence apply to a new table only.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Schema\ColumnDiff;
 * use KaririCode\ORM\Core\Schema\TableDiff;
 *
 * $unchanged = new TableDiff(tableName: 'orders', isNew: false, columnChanges: []);
 * $changed = new TableDiff(
 *     tableName: 'orders',
 *     isNew: false,
 *     columnChanges: [new ColumnDiff('note', 'add', toType: 'TEXT', toNullable: true)],
 * );
 *
 * assert($unchanged->isEmpty());
 * assert(!$changed->isEmpty());
 * ```
 *
 * References: SPEC-001 §10.1.
 *
 * @api
 */
final class TableDiff
{
    /**
     * @param string           $tableName       qualified table name (schema.table or table)
     * @param bool             $isNew           true = table does not exist yet
     * @param list<ColumnDiff> $columnChanges
     * @param list<string>     $indexesToAdd    raw CREATE INDEX statements
     * @param list<string>     $indexesToDrop   index names to DROP
     * @param bool             $rlsEnabled      whether to emit ALTER TABLE ENABLE ROW LEVEL SECURITY
     * @param list<string>     $rlsPolicies     raw CREATE POLICY statements (if rlsEnabled)
     * @param list<string>     $primaryKey      the key columns of a new table
     * @param string|null      $identityColumn  the database-generated id column of a new table
     * @param string|null      $sequenceName    the id sequence a new table's entity takes ids from
     * @param int              $sequenceIncrement that sequence's INCREMENT BY (the allocation size)
     */
    public function __construct(
        public readonly string  $tableName,
        public readonly bool    $isNew,
        public readonly array   $columnChanges,
        public readonly array   $indexesToAdd      = [],
        public readonly array   $indexesToDrop     = [],
        public readonly bool    $rlsEnabled        = false,
        public readonly array   $rlsPolicies       = [],
        public readonly array   $primaryKey        = [],
        public readonly ?string $identityColumn    = null,
        public readonly ?string $sequenceName      = null,
        public readonly int     $sequenceIncrement = 1,
    ) {}

    public function isEmpty(): bool
    {
        return !$this->isNew
            && $this->columnChanges === []
            && $this->indexesToAdd  === []
            && $this->indexesToDrop === []
            && !$this->rlsEnabled;
    }
}

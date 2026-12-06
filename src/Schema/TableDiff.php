<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema;

// ── TableDiff ────────────────────────────────────────────────────────

/**
 * All differences for one table: whether it is new, its column changes,
 * indexes to add or drop, and the RLS statements of a new tenant table.
 *
 * SchemaComparator fills the columns and RLS parts (never the indexes);
 * MigrationGenerator turns the whole into up() and down() statements.
 *
 * Preconditions: indexesToAdd holds complete CREATE INDEX statements.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `if (!$diff->isEmpty()) { $diffs[] = $diff; }`
 *
 * References: SPEC-001 §10.1.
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
     */
    public function __construct(
        public readonly string $tableName,
        public readonly bool   $isNew,
        public readonly array  $columnChanges,
        public readonly array  $indexesToAdd    = [],
        public readonly array  $indexesToDrop   = [],
        public readonly bool   $rlsEnabled      = false,
        public readonly array  $rlsPolicies     = [],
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

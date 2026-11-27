<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema;

// ── TableDiff ────────────────────────────────────────────────────────

/**
 * Represents all detected changes for a single entity table.
 *
 * Produced by SchemaComparator::diff() and consumed by MigrationGenerator
 * to produce executable migration files.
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

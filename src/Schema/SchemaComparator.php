<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;
use KaririCode\ORM\Schema\Dialect\SqliteDialect;

// ── SchemaComparator ─────────────────────────────────────────────────

/**
 * Introspects the live database schema and computes the diff between the
 * ORM mapping (ClassMetadata) and the current database state.
 *
 * The diff is consumed by MigrationGenerator to produce executable migration
 * files. SchemaComparator never writes to the database — it is read-only.
 *
 * Type mapping and type comparison are delegated to the injected Dialect,
 * making SchemaComparator portable across PostgreSQL, MySQL, and SQLite.
 * Defaults to PostgreSqlDialect for backwards compatibility.
 *
 * KaririCode differentiator: when an entity is #[Entity(rlsEnabled: true)],
 * SchemaComparator emits ALTER TABLE ... ENABLE ROW LEVEL SECURITY and a
 * default tenant isolation policy automatically (PostgreSQL only —
 * non-PostgreSQL dialects skip RLS policy generation).
 *
 * ADR-ORM-014: SchemaComparator introspects via information_schema, which is
 * available on PostgreSQL 9.4+, MySQL 5.7+, and SQLite 3.x.
 */
final class SchemaComparator
{

    private readonly Dialect $dialect;

    public function __construct(
        private readonly DatabaseConnection       $connection,
        private readonly MetadataRegistry $metadata,
        ?Dialect $dialect = null,
    ) {
        // Default follows the connection's driver instead of assuming PostgreSQL
        $this->dialect = $dialect ?? match ($connection->driverName()) {
            'mysql'  => new MySqlDialect(),
            'sqlite' => new SqliteDialect(),
            default  => new PostgreSqlDialect(),
        };
    }

    // ── Public API ───────────────────────────────────────────────────────

    /**
     * Computes the diff between the ORM mapping and the live schema for
     * every registered entity class.
     *
     * @param list<class-string> $entityClasses  empty = diff all registered
     * @return list<TableDiff>
     */
    public function diff(array $entityClasses = []): array
    {
        $diffs = [];

        $classes = $entityClasses !== []
            ? $entityClasses
            : $this->metadata->registeredClasses();

        foreach ($classes as $class) {
            $meta = $this->metadata->get($class);
            $diff = $this->diffEntity($meta);
            if (!$diff->isEmpty()) {
                $diffs[] = $diff;
            }
        }

        return $diffs;
    }

    /**
     * Returns a TableDiff for a single entity class.
     */
    public function diffEntity(ClassMetadata $meta): TableDiff
    {
        $tableName   = $meta->qualifiedTable();
        $liveColumns = $this->introspectColumns($meta->table, $meta->schema);
        $isNew       = $liveColumns === [];

        $columnChanges = [];

        if ($isNew) {
            // All columns are new
            foreach ($this->allColumns($meta) as $colName => $colDef) {
                $columnChanges[] = new ColumnDiff(
                    columnName: $colName,
                    changeType: 'add',
                    toType: $colDef['type'],
                    toNullable: $colDef['nullable'],
                );
            }
        } else {
            // Diff existing columns
            $mappedColumns = $this->allColumns($meta);

            foreach ($mappedColumns as $colName => $colDef) {
                if (!isset($liveColumns[$colName])) {
                    $columnChanges[] = new ColumnDiff(
                        columnName: $colName,
                        changeType: 'add',
                        toType: $colDef['type'],
                        toNullable: $colDef['nullable'],
                    );
                } else {
                    $live = $liveColumns[$colName];
                    if (!$this->typesMatch($live['type'], $colDef['type'])) {
                        $columnChanges[] = new ColumnDiff(
                            columnName:   $colName,
                            changeType:   'modify',
                            fromType:     $live['type'],
                            toType:       $colDef['type'],
                            fromNullable: $live['nullable'],
                            toNullable:   $colDef['nullable'],
                        );
                    }
                }
            }
        }

        // RLS policies for new tables — PostgreSQL only
        $rlsPolicies = [];
        if ($meta->rlsEnabled && $isNew && $this->dialect->driverName() === 'pgsql') {
            $rlsPolicies = $this->generateRlsPolicies($meta);
        }

        return new TableDiff(
            tableName:     $tableName,
            isNew:         $isNew,
            columnChanges: $columnChanges,
            rlsEnabled:    $meta->rlsEnabled && $isNew,
            rlsPolicies:   $rlsPolicies,
        );
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Returns all mapped columns for the entity (id + data + soft-delete).
     *
     * @return array<string, array{type: string, nullable: bool}>
     */
    private function allColumns(ClassMetadata $meta): array
    {
        $cols = [];

        // Primary key
        $cols[$meta->idColumn->columnName] = [
            'type'     => $this->mapType($meta->idColumn->type),
            'nullable' => false,
        ];

        // Data columns
        foreach ($meta->columns as $col) {
            $cols[$col->columnName] = [
                'type'     => $this->mapType($col->type),
                'nullable' => $col->nullable,
            ];
        }

        // Soft-delete column (if applicable)
        if ($meta->softDeleteColumn !== null) {
            $cols[$meta->softDeleteColumn] = [
                'type'     => $this->dialect->timestampColumnType(),
                'nullable' => true,
            ];
        }

        // Version column (optimistic locking)
        if ($meta->versionColumn !== null) {
            $cols[$meta->versionColumn] = [
                'type'     => 'INTEGER',
                'nullable' => false,
            ];
        }

        return $cols;
    }

    /**
     * Introspects live columns from information_schema.
     *
     * @return array<string, array{type: string, nullable: bool}>
     */
    private function introspectColumns(string $table, string $schema): array
    {
        $sql = "SELECT column_name, data_type, is_nullable
                FROM information_schema.columns
                WHERE table_schema = :schema
                  AND table_name   = :table
                ORDER BY ordinal_position";

        $rows    = $this->connection->fetchAll($sql, ['schema' => $schema, 'table' => $table]);
        $columns = [];

        foreach ($rows as $row) {
            $columns[$row['column_name']] = [
                'type'     => strtoupper($row['data_type']),
                'nullable' => $row['is_nullable'] === 'YES',
            ];
        }

        return $columns;
    }

    private function mapType(string $phpType): string
    {
        return $this->dialect->mapType($phpType);
    }

    private function typesMatch(string $liveType, string $mappedType): bool
    {
        return $this->dialect->typesMatch($liveType, $mappedType);
    }

    /**
     * Generates default RLS policies for a tenant-scoped table.
     *
     * Creates a permissive SELECT/INSERT/UPDATE/DELETE policy that checks
     * app.current_tenant against the tenant_id column.
     *
     * @return list<string>
     */
    private function generateRlsPolicies(ClassMetadata $meta): array
    {
        $table = $meta->qualifiedTable();
        $name  = str_replace('.', '_', $meta->table);

        return [
            "ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY",
            "ALTER TABLE {$table} FORCE ROW LEVEL SECURITY",
            "CREATE POLICY {$name}_tenant_isolation ON {$table}
    USING (tenant_id::text = current_setting('app.current_tenant', true))
    WITH CHECK (tenant_id::text = current_setting('app.current_tenant', true))",
        ];
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema;

use KaririCode\ORM\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Mapping\ClassMetadata;
use KaririCode\ORM\Mapping\MetadataRegistry;
use KaririCode\ORM\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;
use KaririCode\ORM\Schema\Dialect\SqliteDialect;

// ── SchemaComparator ─────────────────────────────────────────────────

/**
 * Compares the mapping with the live database and returns TableDiffs for
 * MigrationGenerator; it only reads.
 *
 * For each entity it introspects information_schema.columns: a missing
 * table is new; otherwise mapped columns that are absent are added, types
 * the Dialect does not consider equal are modified, and live columns the
 * mapping lacks are left alone. For a new table of an #[Entity(rlsEnabled: true)] entity on
 * PostgreSQL it adds ENABLE and FORCE ROW LEVEL SECURITY and a policy on
 * tenant_id against app.current_tenant. Indexes and embedded columns are
 * not compared.
 *
 * Preconditions: PostgreSQL, or MySQL with the entity's schema set to the
 * database name; SQLite has no information_schema. The default policy
 * assumes a tenant_id column.
 *
 * Thread-safety: stateless.
 *
 * Side effects: catalog reads only.
 *
 * Example:
 *
 *     $diffs = (new SchemaComparator($connection, $metadata))->diff([Order::class]);
 *
 * References: ADR-007; SPEC-001 §10.1; QD-V433-COMPLIANCE (findings).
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

        // A new table has no live columns, so every mapped column is an addition.
        $columnChanges = $this->columnChanges($meta, $liveColumns);

        // RLS policies for new tables — PostgreSQL only
        $rlsPolicies = [];
        if ($meta->rlsEnabled && $isNew && $this->dialect->driverName() === 'pgsql') {
            $rlsPolicies = $this->generateRlsPolicies($meta);
        }

        return new TableDiff(
            tableName: $tableName,
            isNew: $isNew,
            columnChanges: $columnChanges,
            rlsEnabled: $meta->rlsEnabled && $isNew,
            rlsPolicies: $rlsPolicies,
        );
    }

    // ── Private ──────────────────────────────────────────────────────────

    /**
     * Mapped columns missing from the live table are added; columns whose type
     * differs are modified; live columns that are not mapped are left alone.
     *
     * @param array<string, array{type: string, nullable: bool}> $liveColumns
     * @return list<ColumnDiff>
     */
    private function columnChanges(ClassMetadata $meta, array $liveColumns): array
    {
        $changes = [];
        foreach ($this->allColumns($meta) as $colName => $colDef) {
            $live = $liveColumns[$colName] ?? null;
            if ($live === null) {
                $changes[] = new ColumnDiff(
                    columnName: $colName,
                    changeType: 'add',
                    toType: $colDef['type'],
                    toNullable: $colDef['nullable'],
                );
            } elseif (!$this->typesMatch($live['type'], $colDef['type'])) {
                $changes[] = new ColumnDiff(
                    columnName: $colName,
                    changeType: 'modify',
                    fromType: $live['type'],
                    toType: $colDef['type'],
                    fromNullable: $live['nullable'],
                    toNullable: $colDef['nullable'],
                );
            }
        }

        return $changes;
    }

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
            $columns[ScalarValue::string($row['column_name'] ?? null, 'column_name')] = [
                'type'     => strtoupper(ScalarValue::string($row['data_type'] ?? null, 'data_type')),
                'nullable' => ($row['is_nullable'] ?? null) === 'YES',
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
        $name  = str_replace(search: '.', replace: '_', subject: $meta->table);

        return [
            "ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY",
            "ALTER TABLE {$table} FORCE ROW LEVEL SECURITY",
            "CREATE POLICY {$name}_tenant_isolation ON {$table}
    USING (tenant_id::text = current_setting('app.current_tenant', true))
    WITH CHECK (tenant_id::text = current_setting('app.current_tenant', true))",
        ];
    }
}

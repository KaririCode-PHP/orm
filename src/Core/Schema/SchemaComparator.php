<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema;

use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Core\Mapping\ClassMetadata;
use KaririCode\ORM\Core\Mapping\ColumnMetadata;
use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;

// ── SchemaComparator ─────────────────────────────────────────────────

/**
 * Compares the mapping with the live database and returns TableDiffs for
 * MigrationGenerator; it only reads.
 *
 * For each entity it reads the live table through the Dialect's catalog
 * queries (information_schema on PostgreSQL and MySQL, where 'public' means
 * the current database; pragma_table_info on SQLite). A missing table is
 * new; otherwise mapped columns that are absent are added, types the
 * Dialect does not consider equal are modified, and live columns the
 * mapping lacks are left alone. The mapped columns include the embedded
 * ones, the soft-delete and the version column. Each #[Index] whose name
 * the table lacks is created; live indexes the mapping lacks are left
 * alone. A single-table hierarchy is compared once, through its root: the
 * table holds the discriminator column, every class's columns, nullable
 * when a subclass declares them, and every class's indexes. A new table
 * carries its primary key, its identity column and the id sequence of a
 * sequence-strategy entity. For a new table of an
 * #[Entity(rlsEnabled: true)] entity on PostgreSQL it adds ENABLE and FORCE
 * ROW LEVEL SECURITY and a policy on tenant_id against app.current_tenant.
 *
 * Preconditions: the default policy assumes a tenant_id column.
 *
 * Thread-safety: stateless.
 *
 * Side effects: catalog reads only.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Core\Schema\SchemaComparator;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public int $totalCents;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');   // the column is not there yet
 *
 * $comparator = new SchemaComparator($db, new MetadataRegistry(new AttributeReader()));
 * [$diff] = $comparator->diff([Order::class]);
 *
 * assert($diff->tableName === 'orders' && !$diff->isNew);
 * assert($diff->columnChanges[0]->columnName === 'total_cents' && $diff->columnChanges[0]->isAdd());
 * ```
 *
 * References: ADR-007, ADR-018; SPEC-001 §10.1.
 *
 * @api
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
        $this->dialect = $dialect ?? DialectResolver::forDriver($connection->driverName());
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
            if ($meta->inheritanceRoot !== null) {
                // A subclass lives in its root's table, which the root's diff covers
                continue;
            }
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
        $liveColumns = $this->introspectColumns($meta->table, $meta->schema);
        $isNew       = $liveColumns === [];

        $newRls = $meta->rlsEnabled && $isNew;
        $key    = $isNew ? self::keyOfNewTable($meta) : ['columns' => [], 'identity' => null, 'sequence' => null, 'increment' => 1];

        return new TableDiff(
            tableName: $meta->qualifiedTable(),
            isNew: $isNew,
            // A new table has no live columns, so every mapped column is an addition.
            columnChanges: $this->columnChanges($meta, $liveColumns),
            indexesToAdd: $this->indexesToAdd(meta: $meta, isNew: $isNew),
            rlsEnabled: $newRls,
            // RLS policies for new tables — PostgreSQL only
            rlsPolicies: $newRls && $this->dialect->driverName() === 'pgsql' ? $this->generateRlsPolicies($meta) : [],
            primaryKey: $key['columns'],
            identityColumn: $key['identity'],
            sequenceName: $key['sequence'],
            sequenceIncrement: $key['increment'],
        );
    }

    /**
     * A new table's key: its columns, the identity column of an identity id,
     * the sequence and allocation size of a sequence id.
     *
     * @return array{columns: list<string>, identity: string|null, sequence: string|null, increment: int}
     */
    private static function keyOfNewTable(ClassMetadata $meta): array
    {
        $id       = $meta->idColumn;
        $strategy = $meta->isCompositePk() ? 'assigned' : $id->idStrategy;

        return [
            'columns'   => array_map(static fn(ColumnMetadata $c): string => $c->columnName, $meta->allIdColumns()),
            'identity'  => $strategy === 'identity' ? $id->columnName : null,
            'sequence'  => $strategy === 'sequence' ? $meta->idSequence() : null,
            'increment' => $strategy === 'sequence' ? $id->allocationSize : 1,
        ];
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
     * The CREATE INDEX of each #[Index] the live table lacks by name; all of
     * them for a new table.
     *
     * @return list<string>
     */
    private function indexesToAdd(ClassMetadata $meta, bool $isNew): array
    {
        $indexes = $this->indexesOf($meta);
        if ($indexes === []) {
            return [];
        }

        $live = $isNew ? [] : array_column($this->rows($this->dialect->indexesSql($meta->schema, $meta->table)), 'index_name');

        return array_values(array_map(
            fn(IndexMetadata $index): string => $this->dialect->createIndexSql($meta->qualifiedTable(), $index),
            array_filter($indexes, static fn(IndexMetadata $index): bool => !in_array(needle: $index->name, haystack: $live, strict: true)),
        ));
    }

    /**
     * The class's #[Index] declarations and, in a single-table hierarchy,
     * those of every class in its map, which share the table; one per name.
     *
     * @return array<string, IndexMetadata> by name
     */
    private function indexesOf(ClassMetadata $meta): array
    {
        $indexes = [];
        foreach ([$meta, ...array_map($this->metadata->get(...), $meta->discriminator->map ?? [])] as $class) {
            foreach ($class->indexes as $index) {
                $indexes[$index->name] = $index;
            }
        }

        return $indexes;
    }

    /**
     * Returns all mapped columns for the entity: the key, the data and
     * embedded columns, the soft-delete and the version column.
     *
     * @return array<string, array{type: string, nullable: bool}>
     */
    private function allColumns(ClassMetadata $meta): array
    {
        $cols = [];

        // Primary key, every column of a composite one
        foreach ($meta->allIdColumns() as $id) {
            $cols[$id->columnName] = [
                'type'     => $this->mapType($id->type),
                'nullable' => false,
            ];
        }

        // Data columns, then the columns of the embedded objects
        foreach ([...$meta->columns, ...$meta->embeddedColumns] as $col) {
            $cols[$col->columnName] = [
                'type'     => $this->mapType($col->type),
                'nullable' => $col->nullable,
            ];
        }

        // A single-table hierarchy: the discriminator, and every subclass's own columns,
        // nullable since the other classes' rows leave them empty
        if ($meta->discriminator !== null) {
            $cols[$meta->discriminator->column] = ['type' => $this->mapType('string'), 'nullable' => false];
            foreach ($meta->discriminator->map as $class) {
                foreach ([...$this->metadata->get($class)->columns, ...$this->metadata->get($class)->embeddedColumns] as $col) {
                    $cols[$col->columnName] ??= ['type' => $this->mapType($col->type), 'nullable' => true];
                }
            }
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
     * The live columns, through the Dialect's catalog query.
     *
     * @return array<string, array{type: string, nullable: bool}>
     */
    private function introspectColumns(string $table, string $schema): array
    {
        $columns = [];

        foreach ($this->rows($this->dialect->columnsSql($schema, $table)) as $row) {
            $columns[ScalarValue::string($row['column_name'] ?? null, 'column_name')] = [
                'type'     => strtoupper(ScalarValue::string($row['data_type'] ?? null, 'data_type')),
                'nullable' => ($row['is_nullable'] ?? null) === 'YES',
            ];
        }

        return $columns;
    }

    /** @return list<array<string, mixed>> */
    private function rows(\KaririCode\ORM\Core\Query\SqlFragment $query): array
    {
        return $this->connection->fetchAll($query->sql, $query->bindings);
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

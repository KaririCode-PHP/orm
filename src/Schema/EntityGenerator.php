<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema;

use KaririCode\ORM\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Exception\MappingException;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;

// ── EntityGenerator ──────────────────────────────────────────────────

/**
 * Writes an entity class stub from a live table, or one per table of a
 * schema: a starting point to review, not a finished mapping.
 *
 * It reads information_schema for columns and the primary key, and emits
 * #[Entity] (rlsEnabled when pg_class says the table has row security),
 * #[Id] (identity when the column default is a sequence) or #[CompositeId],
 * #[Column] with type and nullability, #[SoftDeletable] for a deleted_at,
 * deleted_on or archived_at column and #[Version] for version,
 * lock_version, row_version or optimistic_lock. Properties are public
 * readonly, except the soft-delete and version ones, which the ORM writes.
 *
 * Preconditions: PostgreSQL or MySQL (SQLite has no information_schema);
 * relations, value objects and timestamps that change need hand edits.
 * The file is {directory}/{ClassName}.php.
 *
 * Thread-safety: stateless.
 *
 * Side effects: reads the catalog; writes files.
 *
 * Example:
 *
 *     $generator = new EntityGenerator($connection);
 *     $path      = $generator->generateEntity(table: 'invoices', schema: 'billing');
 *
 * References: SPEC-001 §10.2; QD-V433-COMPLIANCE (findings).
 */
final class EntityGenerator
{
    private readonly Dialect $dialect;

    public function __construct(
        private readonly DatabaseConnection $connection,
        ?Dialect                    $dialect = null,
    ) {
        $this->dialect = $dialect ?? new PostgreSqlDialect();
    }

    // ── Public API ───────────────────────────────────────────────────────

    /**
     * Generates a PHP entity stub for the given table.
     *
     * @param string $table      table name (without schema prefix)
     * @param string $schema     schema name (default: 'public')
     * @param string $namespace  PHP namespace for the generated class
     * @param string $directory  absolute path to write the file into
     * @param string|null $className  overrides auto-generated class name (PascalCase of table)
     * @return string  absolute path of the generated file
     *
     * @throws \KaririCode\ORM\Exception\MappingException if the table does not exist in the live DB (5204)
     */
    public function generateEntity(
        string  $table,
        string  $schema    = 'public',
        string  $namespace = 'App\\Domain',
        string  $directory = '.',
        ?string $className = null,
    ): string {
        $columns    = $this->introspectColumns($table, $schema);
        $primaryKey = $this->detectPrimaryKey($table, $schema);

        if ($columns === []) {
            throw MappingException::tableNotIntrospectable($schema, $table);
        }

        $rlsEnabled = $this->detectRls($table, $schema);
        $className  = $className ?? $this->toPascalCase($table);
        $content    = $this->render(
            source: ['table' => $table, 'schema' => $schema, 'columns' => $columns, 'primaryKey' => $primaryKey, 'rlsEnabled' => $rlsEnabled],
            namespace: $namespace,
            className: $className,
        );

        if (!is_dir($directory)) {
            mkdir(directory: $directory, permissions: 0755, recursive: true);
        }

        $path = rtrim($directory, '/') . "/{$className}.php";
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Generates entity stubs for all tables in a schema.
     *
     * @return list<string>  paths of generated files
     */
    public function generateSchema(
        string $schema    = 'public',
        string $namespace = 'App\\Domain',
        string $directory = '.',
    ): array {
        $tables = $this->introspectTables($schema);
        $paths  = [];

        foreach ($tables as $table) {
            $paths[] = $this->generateEntity(table: $table, schema: $schema, namespace: $namespace, directory: $directory);
        }

        return $paths;
    }

    // ── Introspection ────────────────────────────────────────────────────

    /**
     * @return list<array{name: string, sql_type: string, nullable: bool, default: string|null}>
     */
    private function introspectColumns(string $table, string $schema): array
    {
        $sql = "SELECT column_name, data_type, is_nullable, column_default
                FROM information_schema.columns
                WHERE table_schema = :schema
                  AND table_name   = :table
                ORDER BY ordinal_position";

        $rows   = $this->connection->fetchAll($sql, ['schema' => $schema, 'table' => $table]);
        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'name'     => ScalarValue::string($row['column_name'] ?? null, 'column_name'),
                'sql_type' => strtolower(ScalarValue::string($row['data_type'] ?? null, 'data_type')),
                'nullable' => ($row['is_nullable'] ?? null) === 'YES',
                'default'  => self::nullableString($row['column_default'] ?? null, 'column_default'),
            ];
        }

        return $result;
    }

    /**
     * The primary key column name(s) of the table.
     *
     * @return list<string>
     */
    private function detectPrimaryKey(string $table, string $schema): array
    {
        // Works on PostgreSQL, MySQL, and SQLite (via information_schema.table_constraints)
        $sql = "SELECT kcu.column_name
                FROM information_schema.table_constraints tc
                JOIN information_schema.key_column_usage kcu
                  ON kcu.constraint_name = tc.constraint_name
                 AND kcu.table_schema    = tc.table_schema
                 AND kcu.table_name      = tc.table_name
                WHERE tc.constraint_type = 'PRIMARY KEY'
                  AND tc.table_schema    = :schema
                  AND tc.table_name      = :table
                ORDER BY kcu.ordinal_position";

        $rows = $this->connection->fetchAll($sql, ['schema' => $schema, 'table' => $table]);

        return self::strings(array_column($rows, 'column_name'), 'column_name');
    }

    /**
     * Detects whether the table has RLS enabled (PostgreSQL only).
     */
    private function detectRls(string $table, string $schema): bool
    {
        if ($this->dialect->driverName() !== 'pgsql') {
            return false;
        }

        $sql = "SELECT COUNT(*) AS cnt
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE c.relname    = :table
                  AND n.nspname    = :schema
                  AND c.relrowsecurity = true";

        try {
            $row = $this->connection->fetchOne($sql, ['schema' => $schema, 'table' => $table]);
            return ((int) filter_var($row['cnt'] ?? 0, FILTER_VALIDATE_INT)) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Returns all user table names in the given schema.
     *
     * @return list<string>
     */
    private function introspectTables(string $schema): array
    {
        $sql = "SELECT table_name
                FROM information_schema.tables
                WHERE table_schema = :schema
                  AND table_type   = 'BASE TABLE'
                ORDER BY table_name";

        $rows = $this->connection->fetchAll($sql, ['schema' => $schema]);
        return self::strings(array_column($rows, 'table_name'), 'table_name');
    }

    // ── Code generation ──────────────────────────────────────────────────

    /**
     * @param array{
     *   table: string,
     *   schema: string,
     *   columns: list<array{name: string, sql_type: string, nullable: bool, default: string|null}>,
     *   primaryKey: list<string>,
     *   rlsEnabled: bool
     * } $source the introspected table
     */
    private function render(array $source, string $namespace, string $className): string
    {
        ['table' => $table, 'schema' => $schema, 'columns' => $columns, 'primaryKey' => $primaryKey, 'rlsEnabled' => $rlsEnabled] = $source;
        $pkSet         = array_flip($primaryKey);
        $isComposite   = count($primaryKey) > 1;
        $softDelete    = $this->detectSoftDeleteColumn($columns);
        $versionColumn = $this->detectVersionColumn($columns);
        $lines = [];
        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = 'declare(strict_types=1);';
        $lines[] = '';
        $lines[] = "namespace {$namespace};";
        $lines[] = '';

        // Imports
        array_push($lines, ...self::imports(isComposite: $isComposite, softDelete: $softDelete, versionColumn: $versionColumn));

        $lines[] = '';
        $lines[] = '// ── ' . $className . ' ' . str_repeat('─', max(0, 68 - strlen($className))) . '';
        $lines[] = '';

        // Class attribute
        $entityArgs = [];
        $entityArgs[] = "table: '{$table}'";
        if ($schema !== 'public') {
            $entityArgs[] = "schema: '{$schema}'";
        }
        if ($rlsEnabled) {
            $entityArgs[] = 'rlsEnabled: true';
        }

        if ($softDelete !== null) {
            $lines[] = "#[SoftDeletable(column: '{$softDelete}')]";
        }
        $lines[] = '#[Entity(' . implode(', ', $entityArgs) . ')]';
        $lines[] = 'final class ' . $className . ' implements EntityContract';
        $lines[] = '{';

        foreach ($columns as $col) {
            $lines[] = '';
            array_push($lines, ...$this->property(
                col: $col,
                pkSet: $pkSet,
                isComposite: $isComposite,
                specialColumns: ['softDelete' => $softDelete, 'version' => $versionColumn],
            ));
        }

        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * The use statements the generated class needs.
     *
     * @return list<string>
     */
    private static function imports(bool $isComposite, ?string $softDelete, ?string $versionColumn): array
    {
        $lines = [
            'use KaririCode\\ORM\\Attribute\\Column;',
            'use KaririCode\\ORM\\Attribute\\Entity;',
            'use KaririCode\\ORM\\Contract\\Entity as EntityContract;',
            $isComposite ? 'use KaririCode\\ORM\\Attribute\\CompositeId;' : 'use KaririCode\\ORM\\Attribute\\Id;',
        ];
        if ($softDelete !== null) {
            $lines[] = 'use KaririCode\\ORM\\Attribute\\SoftDeletable;';
        }
        if ($versionColumn !== null) {
            $lines[] = 'use KaririCode\\ORM\\Attribute\\Version;';
        }

        return $lines;
    }

    /**
     * The attribute and declaration lines of one column's property.
     *
     * @param array{name: string, sql_type: string, nullable: bool, default: string|null} $col
     * @param array<string, int>                                                       $pkSet
     * @param array{softDelete: ?string, version: ?string}                             $specialColumns
     * @return list<string>
     */
    private function property(array $col, array $pkSet, bool $isComposite, array $specialColumns): array
    {
        $name     = $col['name'];
        $isPk     = isset($pkSet[$name]);
        $nullable = $col['nullable'];
        $phpType  = $this->toPhpType($col['sql_type'], $nullable);
        $propName = $this->toCamelCase($name);

        if ($isPk && !$isComposite) {
            $strategy = $this->detectIdStrategy($col);
            return ["    #[Id(strategy: '{$strategy}')]", "    public readonly {$phpType} \${$propName};"];
        }

        if ($isPk) {   // composite PK component
            return ["    #[CompositeId]", "    public readonly {$phpType} \${$propName};"];
        }

        if ($name === $specialColumns['softDelete']) {
            // Soft-delete column — must carry #[Column] for ORM's propertyForColumn()
            // to resolve it during restore() and identity-map soft-delete checks.
            // NOT readonly: the ORM re-stamps this property in-memory after the
            // soft-delete/restore UPDATE, which a readonly property would reject
            // (readonly also forbids the `= null` default — fatal error).
            return [
                "    #[Column(name: '{$name}', type: 'datetime_immutable', nullable: true)]",
                "    public ?\\DateTimeImmutable \${$propName} = null;",
            ];
        }

        if ($name === $specialColumns['version']) {
            // Version column — NOT readonly: the UoW increments it in-memory after
            // each UPDATE. readonly would reject both the increment and the `= 0`
            // default (readonly properties cannot declare default values).
            return ["    #[Version]", "    public int \${$propName} = 0;"];
        }

        $ormType  = $this->toOrmType($col['sql_type']);
        $nullAttr = $nullable ? ', nullable: true' : '';

        return [
            "    #[Column(name: '{$name}', type: '{$ormType}'{$nullAttr})]",
            "    public readonly {$phpType} \${$propName};",
        ];
    }

    // ── Type mapping ─────────────────────────────────────────────────────

    private function toPhpType(string $sqlType, bool $nullable): string
    {
        $base = match (true) {
            str_contains($sqlType, 'int')                           => 'int',
            str_contains($sqlType, 'bool')                          => 'bool',
            in_array(needle: $sqlType, haystack: ['real', 'float', 'double precision',
                'numeric', 'decimal'], strict: true)        => 'float',
            str_contains($sqlType, 'timestamp')
                || str_contains($sqlType, 'date')
                || str_contains($sqlType, 'time')                   => '\\DateTimeImmutable',
            str_contains($sqlType, 'uuid')                          => 'string',
            str_contains($sqlType, 'json')                          => 'array',
            default                                                  => 'string',
        };

        return $nullable ? '?' . $base : $base;
    }

    private function toOrmType(string $sqlType): string
    {
        return match (true) {
            str_contains($sqlType, 'uuid')                          => 'uuid',
            str_contains($sqlType, 'bigint')                        => 'int',
            str_contains($sqlType, 'int')                           => 'int',
            str_contains($sqlType, 'bool')                          => 'bool',
            in_array(needle: $sqlType, haystack: ['real', 'float', 'double precision'], strict: true) => 'float',
            in_array(needle: $sqlType, haystack: ['numeric', 'decimal'], strict: true)        => 'decimal',
            str_contains($sqlType, 'timestamp')                     => 'datetime_immutable',
            str_contains($sqlType, 'date')                          => 'datetime_immutable',
            str_contains($sqlType, 'json')                          => 'json',
            default                                                  => 'string',
        };
    }

    /** @param array{name: string, sql_type: string, nullable: bool, default: string|null} $col */
    private function detectIdStrategy(array $col): string
    {
        $default = strtolower($col['default'] ?? '');
        if (str_contains($default, 'nextval') || str_contains($default, 'auto_increment')) {
            return 'identity';
        }
        if (str_contains($default, 'gen_random_uuid') || str_contains($default, 'uuid_generate')) {
            return 'assigned'; // UUID assigned before persist
        }
        return 'assigned';
    }

    // ── Detection helpers ────────────────────────────────────────────────

    /** @param list<array{name: string, ...}> $columns */
    private function detectSoftDeleteColumn(array $columns): ?string
    {
        foreach ($columns as $col) {
            if (in_array(needle: $col['name'], haystack: ['deleted_at', 'deleted_on', 'archived_at'], strict: true)) {
                return $col['name'];
            }
        }
        return null;
    }

    /** @param list<array{name: string, ...}> $columns */
    private function detectVersionColumn(array $columns): ?string
    {
        foreach ($columns as $col) {
            if (in_array(needle: $col['name'], haystack: ['version', 'lock_version', 'row_version', 'optimistic_lock'], strict: true)) {
                return $col['name'];
            }
        }
        return null;
    }


    // ── Naming ───────────────────────────────────────────────────────────

    private function toPascalCase(string $snakeCase): string
    {
        return str_replace(search: '_', replace: '', subject: ucwords($snakeCase, '_'));
    }

    private function toCamelCase(string $snakeCase): string
    {
        $pascal = $this->toPascalCase($snakeCase);
        return lcfirst($pascal);
    }

    /**
     * information_schema names as strings.
     *
     * @param list<mixed> $values
     * @return list<string>
     */
    private static function strings(array $values, string $column): array
    {
        return array_map(static fn(mixed $value): string => ScalarValue::string($value, $column), $values);
    }

    private static function nullableString(mixed $value, string $column): ?string
    {
        return $value === null ? null : ScalarValue::string($value, $column);
    }
}

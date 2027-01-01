<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema;

use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;
use KaririCode\ORM\Exception\EntityFileNotWrittenException;
use KaririCode\ORM\Exception\TableNotIntrospectableException;

// ── EntityGenerator ──────────────────────────────────────────────────

/**
 * Writes an entity class stub from a live table, or one per table of a
 * schema: a starting point to review, not a finished mapping.
 *
 * It reads the columns and the primary key through the Dialect's catalog
 * queries, and emits #[Entity] (rlsEnabled when pg_class says the table
 * has row security, PostgreSQL only), #[Id] (identity when the database
 * generates the value: a serial or identity column, AUTO_INCREMENT,
 * SQLite's INTEGER PRIMARY KEY) or #[CompositeId],
 * #[Column] with name, type and nullability, #[SoftDeletable] for a nullable
 * deleted_at, deleted_on or archived_at column of a date or text type and
 * #[Version] for an integer version, lock_version, row_version or
 * optimistic_lock. Properties are public readonly, except the soft-delete
 * and version ones, which the ORM writes. A decimal is a string, which
 * keeps its digits; a type the ORM has no converter for (a time, an
 * interval, an array of PostgreSQL) is a string too. A bytea of
 * PostgreSQL needs a converter of your own: the string one refuses it.
 * On MySQL and MariaDB, change by hand the int of a BIGINT UNSIGNED that
 * can pass PHP_INT_MAX, because the value is cut there without an error,
 * and the string of a BIT(n), because a write of it is refused or stores
 * another number without an error.
 *
 * Preconditions: without a Dialect, the connection's driver picks one;
 * relations, value objects and timestamps that change need hand edits, and
 * so does a table without a primary key, whose class has no id (5202). A
 * table named by a PHP keyword needs className. The file is
 * {directory}/{ClassName}.php, and replaces one that exists.
 *
 * Thread-safety: stateless.
 *
 * Side effects: reads the catalog; writes files.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Schema\EntityGenerator;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE invoices (id INTEGER PRIMARY KEY, total_cents INTEGER NOT NULL)');
 *
 * $directory = sys_get_temp_dir() . '/orm-entities-' . getmypid();
 * $path = (new EntityGenerator($db))->generateEntity(table: 'invoices', directory: $directory);
 * $code = file_get_contents($path);
 * unlink($path);
 * rmdir($directory);
 *
 * assert(str_contains($code, 'final class Invoices') && str_contains($code, '$totalCents'));
 * ```
 *
 * References: ADR-018; SPEC-001 §10.2.
 *
 * @api
 */
final class EntityGenerator
{
    /** SQL type, in lower case and without its length, to the property's PHP type and the TypeRegistry key; the first match counts. */
    private const array TYPES = [
        '/\bbool/'                                    => ['bool', 'bool'],
        '/^uuid$/'                                    => ['string', 'uuid'],
        '/^jsonb?$/'                                  => ['array', 'json'],
        '/\b(?:bigint|int8)\b/'                       => ['int', 'bigint'],
        '/\b(?:smallint|int2)\b/'                     => ['int', 'smallint'],
        '/\b(?:tiny|medium)?int(?:eger|4)?\b/'        => ['int', 'int'],
        '/^(?:real|float|double)/'                    => ['float', 'float'],
        '/^(?:numeric|decimal|money)\b/'              => ['string', 'decimal'],
        '/^(?:timestamp|timestamptz|datetime|date)\b/' => ['\\DateTimeImmutable', 'datetime_immutable'],
        '/text$/'                                     => ['string', 'text'],
    ];

    private const array SOFT_DELETE_COLUMNS = ['deleted_at', 'deleted_on', 'archived_at'];
    private const array VERSION_COLUMNS     = ['version', 'lock_version', 'row_version', 'optimistic_lock'];

    private readonly Dialect $dialect;

    public function __construct(
        private readonly DatabaseConnection $connection,
        ?Dialect                    $dialect = null,
    ) {
        $this->dialect = $dialect ?? DialectResolver::forDriver($connection->driverName());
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
     * @throws \KaririCode\ORM\Exception\MappingException when the table does not exist in the live DB (5204) or the file cannot be written (5355)
     * @throws \KaririCode\ORM\Exception\QueryException   when a catalog query fails (5221)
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
            throw TableNotIntrospectableException::named($schema, $table);
        }

        $rlsEnabled = $this->detectRls($table, $schema);
        $className  = $className ?? $this->toPascalCase($table);
        $content    = $this->render(
            source: ['table' => $table, 'schema' => $schema, 'columns' => $columns, 'primaryKey' => $primaryKey, 'rlsEnabled' => $rlsEnabled],
            namespace: $namespace,
            className: $className,
        );

        return GeneratedFile::write(directory: $directory, name: "{$className}.php", content: $content)
            ?? throw EntityFileNotWrittenException::inDirectory($directory, $className);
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
     * The live columns, through the Dialect's catalog query.
     *
     * @return list<array{name: string, sql_type: string, nullable: bool, default: string|null, identity: bool}>
     */
    private function introspectColumns(string $table, string $schema): array
    {
        $result = [];

        foreach ($this->rows($this->dialect->columnsSql($schema, $table)) as $row) {
            $result[] = [
                'name'     => ScalarValue::string($row['column_name'] ?? null, 'column_name'),
                'sql_type' => strtolower(ScalarValue::string($row['data_type'] ?? null, 'data_type')),
                'nullable' => ($row['is_nullable'] ?? null) === 'YES',
                'default'  => self::nullableString($row['column_default'] ?? null, 'column_default'),
                'identity' => ($row['is_identity'] ?? null) === 'YES',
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
        return self::strings(array_column($this->rows($this->dialect->primaryKeySql($schema, $table)), 'column_name'), 'column_name');
    }

    /** @return list<array<string, mixed>> */
    private function rows(SqlFragment $query): array
    {
        return $this->connection->fetchAll($query->sql, $query->bindings);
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

        // A failed query leaves it unknown: a stub without rlsEnabled would read without a tenant
        $row = $this->connection->fetchOne($sql, ['schema' => $schema, 'table' => $table]);

        return ((int) filter_var($row['cnt'] ?? 0, FILTER_VALIDATE_INT)) > 0;
    }

    /**
     * Returns all user table names in the given schema.
     *
     * @return list<string>
     */
    private function introspectTables(string $schema): array
    {
        return self::strings(array_column($this->rows($this->dialect->tablesSql($schema)), 'table_name'), 'table_name');
    }

    // ── Code generation ──────────────────────────────────────────────────

    /**
     * @param array{
     *   table: string,
     *   schema: string,
     *   columns: list<array{name: string, sql_type: string, nullable: bool, default: string|null, identity: bool}>,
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
        $entityArgs[] = 'table: ' . self::literal($table);
        if ($schema !== 'public') {
            $entityArgs[] = 'schema: ' . self::literal($schema);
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
     * @param array{name: string, sql_type: string, nullable: bool, default: string|null, identity: bool} $col
     * @param array<string, int>                                                       $pkSet
     * @param array{softDelete: ?string, version: ?string}                             $specialColumns
     * @return list<string>
     */
    private function property(array $col, array $pkSet, bool $isComposite, array $specialColumns): array
    {
        $name     = $col['name'];
        $isPk     = isset($pkSet[$name]);
        $property = $this->toCamelCase($name);
        [$phpType, $ormType] = self::typesOf($col['sql_type']);
        $mapping  = 'name: ' . self::literal($name) . ", type: '{$ormType}'";

        if ($isPk && $isComposite) {
            return ["    #[CompositeId({$mapping})]", "    public readonly {$phpType} \${$property};"];
        }

        if ($isPk) {
            $strategy = $this->detectIdStrategy($col);
            return ["    #[Id(strategy: '{$strategy}')]", "    #[Column({$mapping})]", "    public readonly {$phpType} \${$property};"];
        }

        if ($name === $specialColumns['softDelete']) {
            // Soft-delete column — must carry #[Column] for ORM's propertyForColumn()
            // to resolve it during restore() and identity-map soft-delete checks.
            // NOT readonly: the ORM re-stamps this property in-memory after the
            // soft-delete/restore UPDATE, which a readonly property would reject
            // (readonly also forbids the `= null` default — fatal error).
            return [
                "    #[Column(name: '{$name}', type: 'datetime_immutable', nullable: true)]",
                "    public ?\\DateTimeImmutable \${$property} = null;",
            ];
        }

        if ($name === $specialColumns['version']) {
            // Version column — NOT readonly: the UoW increments it in-memory after
            // each UPDATE. readonly would reject both the increment and the `= 0`
            // default (readonly properties cannot declare default values).
            return ["    #[Version(column: '{$name}')]", "    public int \${$property} = 0;"];
        }

        $nullable = $col['nullable'];

        return [
            "    #[Column({$mapping}" . ($nullable ? ', nullable: true' : '') . ')]',
            '    public readonly ' . ($nullable ? '?' : '') . "{$phpType} \${$property};",
        ];
    }

    // ── Type mapping ─────────────────────────────────────────────────────

    /**
     * The PHP type of the property and the TypeRegistry key whose converter
     * fills it, chosen together so that one accepts what the other gives.
     *
     * @return array{string, string}
     */
    private static function typesOf(string $sqlType): array
    {
        // SQLite gives the type as the DDL wrote it, with its length
        $name = trim((string) preg_replace(pattern: '/\([^)]*\)/', replacement: '', subject: $sqlType));
        foreach (self::TYPES as $pattern => $types) {
            if (preg_match($pattern, $name) === 1) {
                return $types;
            }
        }

        return ['string', 'string'];
    }

    /**
     * identity when the database generates the value (the catalog's is_identity),
     * otherwise assigned: a UUID default is replaced by one set before persist().
     *
     * @param array{name: string, sql_type: string, nullable: bool, default: string|null, identity: bool} $col
     */
    private function detectIdStrategy(array $col): string
    {
        return $col['identity'] ? 'identity' : 'assigned';
    }

    // ── Detection helpers ────────────────────────────────────────────────

    /**
     * A column that is NULL until the ORM writes a date in it.
     *
     * @param list<array{name: string, sql_type: string, nullable: bool, ...}> $columns
     */
    private function detectSoftDeleteColumn(array $columns): ?string
    {
        foreach ($columns as $col) {
            if ($col['nullable'] && in_array(needle: $col['name'], haystack: self::SOFT_DELETE_COLUMNS, strict: true)
                && in_array(needle: self::typesOf($col['sql_type'])[1], haystack: ['datetime_immutable', 'string', 'text'], strict: true)) {
                return $col['name'];
            }
        }
        return null;
    }

    /**
     * A column the ORM can count in: the version of a release is a text.
     *
     * @param list<array{name: string, sql_type: string, ...}> $columns
     */
    private function detectVersionColumn(array $columns): ?string
    {
        foreach ($columns as $col) {
            if (in_array(needle: $col['name'], haystack: self::VERSION_COLUMNS, strict: true) && self::typesOf($col['sql_type'])[0] === 'int') {
                return $col['name'];
            }
        }
        return null;
    }

    // ── Naming ───────────────────────────────────────────────────────────

    /** A name of the database as a PHP identifier: any character PHP has no place for separates words, as "_" does. */
    private function toPascalCase(string $snakeCase): string
    {
        $words = preg_split(pattern: '/[^A-Za-z0-9\x80-\xff]+/', subject: $snakeCase, flags: PREG_SPLIT_NO_EMPTY);
        $name  = implode('', array_map(ucfirst(...), $words !== false ? $words : []));

        return $name === '' || ctype_digit($name[0]) ? '_' . $name : $name;
    }

    private function toCamelCase(string $snakeCase): string
    {
        $pascal = $this->toPascalCase($snakeCase);
        return lcfirst($pascal);
    }

    /** A name of the database as a PHP string: a quote in it stays text. */
    private static function literal(string $name): string
    {
        return "'" . addcslashes($name, "'\\") . "'";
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

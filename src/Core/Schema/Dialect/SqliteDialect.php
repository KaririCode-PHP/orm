<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── SqliteDialect ────────────────────────────────────────────────────

/**
 * SQLite 3.35+ vocabulary: declarations that fit SQLite's type affinity, for
 * tests, local development and embedded use.
 *
 * Types: TEXT for strings, UUIDs, JSON and datetimes (ISO 8601 text),
 * INTEGER for integers and booleans, REAL, NUMERIC. Upserts use ON
 * CONFLICT (…) DO NOTHING or DO UPDATE with EXCLUDED; identifiers are
 * double-quoted; there is no server UUID default.
 *
 * Preconditions: SQLite has no information_schema, so SchemaComparator and
 * EntityGenerator cannot introspect it; no RLS and no advisory locks.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; it returns SQL text.
 *
 * Example: `(new SqliteDialect())->mapType('bool')  // 'INTEGER'`
 *
 * References: SPEC-001 §10.1, §12.
 *
 * @internal
 */
final class SqliteDialect implements Dialect
{
    private const TYPE_MAP = [
        'string'            => 'TEXT',
        'int'               => 'INTEGER',
        'float'             => 'REAL',
        'bool'              => 'INTEGER',   // SQLite has no BOOLEAN; 0/1 convention
        'DateTimeImmutable' => 'TEXT',      // ISO 8601 string
        'DateTime'          => 'TEXT',
        'json'              => 'TEXT',
        'decimal'           => 'NUMERIC',
        'uuid'              => 'TEXT',
        'uuid_strict'       => 'TEXT',
        'text'              => 'TEXT',
        // The TypeRegistry keys #[Column] and PropertyTypeResolver produce
        'datetime'           => 'TEXT',
        'datetime_immutable' => 'TEXT',
        'datetimetz'         => 'TEXT',
        'timestamp'          => 'TEXT',
        'timestamptz'        => 'TEXT',
        'integer'            => 'INTEGER',
        'bigint'             => 'INTEGER',
        'smallint'           => 'INTEGER',
        'double'             => 'REAL',
        'boolean'            => 'INTEGER',
        'numeric'            => 'NUMERIC',
        'money'              => 'NUMERIC',
        'jsonb'              => 'TEXT',
        'array'              => 'TEXT',
        'varchar'            => 'TEXT',
    ];

    private const ALIASES = [
        'VARCHAR'  => 'TEXT',
        'CHAR'     => 'TEXT',
        'BOOLEAN'  => 'INTEGER',
        'DOUBLE'   => 'REAL',
        'FLOAT'    => 'REAL',
        'BLOB'     => 'TEXT',
    ];

    #[\Override]
    public function mapType(string $phpType, ?int $length = null): string
    {
        return self::TYPE_MAP[$phpType] ?? 'TEXT';
    }

    #[\Override]
    public function normaliseType(string $dbType): string
    {
        $upper = strtoupper(trim($dbType));
        return preg_replace(pattern: '/\(\d+(?:,\d+)?\)/', replacement: '', subject: $upper) ?? $upper;
    }

    #[\Override]
    public function typesMatch(string $liveType, string $mappedType): bool
    {
        return $this->canonical($liveType) === $this->canonical($mappedType);
    }

    /** The normalised type, under its alias when it has one. */
    private function canonical(string $type): string
    {
        $normalised = $this->normaliseType($type);

        return self::ALIASES[$normalised] ?? $normalised;
    }

    #[\Override]
    public function uuidDefault(): ?string
    {
        // SQLite has no server-side UUID generation.
        return null;
    }

    #[\Override]
    public function jsonColumnType(): string
    {
        return 'TEXT';
    }

    #[\Override]
    public function timestampColumnType(): string
    {
        return 'TEXT';
    }

    #[\Override]
    public function upsertIgnoreClause(string $conflictColumn): string
    {
        return "ON CONFLICT ({$conflictColumn}) DO NOTHING";
    }

    #[\Override]
    public function upsertUpdateClause(array $conflictColumns, array $updateColumns): string
    {
        $conflict = implode(', ', $conflictColumns);
        $sets     = implode(', ', array_map(
            static fn(string $col) => "{$col} = EXCLUDED.{$col}",
            $updateColumns,
        ));
        return "ON CONFLICT ({$conflict}) DO UPDATE SET {$sets}";
    }

    #[\Override]
    public function nextSequenceValueSql(string $sequence): ?SqlFragment
    {
        return null;
    }

    // ── Catalog ──────────────────────────────────────────────────────────

    #[\Override]
    public function columnsSql(string $schema, string $table): SqlFragment
    {
        // SQLite has one schema per file: $schema does not apply
        return SqlFragment::of(
            "SELECT name AS column_name, type AS data_type,
                    CASE WHEN \"notnull\" = 1 OR pk > 0 THEN 'NO' ELSE 'YES' END AS is_nullable,
                    dflt_value AS column_default,
                    CASE WHEN pk = 1 AND upper(type) = 'INTEGER' THEN 'YES' ELSE 'NO' END AS is_identity
             FROM pragma_table_info(:table)
             ORDER BY cid",
            ['table' => $table],
        );
    }

    #[\Override]
    public function indexesSql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of('SELECT name AS index_name FROM pragma_index_list(:table)', ['table' => $table]);
    }

    #[\Override]
    public function primaryKeySql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of('SELECT name AS column_name FROM pragma_table_info(:table) WHERE pk > 0 ORDER BY pk', ['table' => $table]);
    }

    #[\Override]
    public function tablesSql(string $schema): SqlFragment
    {
        return SqlFragment::of("SELECT name AS table_name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
    }

    // ── DDL ──────────────────────────────────────────────────────────────

    #[\Override]
    public function createIndexSql(string $table, IndexMetadata $index): string
    {
        // SQLite indexes are B-trees
        return ($index->unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . "{$index->name} ON {$table} (" . implode(', ', $index->columns) . ')';
    }

    #[\Override]
    public function dropIndexSql(string $table, string $name): string
    {
        return "DROP INDEX IF EXISTS {$name}";
    }

    #[\Override]
    public function alterColumnTypeSql(string $table, string $column, string $type, bool $nullable): ?string
    {
        // A type change needs the table rebuilt
        return null;
    }

    #[\Override]
    public function dropColumnSql(string $table, string $column): string
    {
        return "ALTER TABLE {$table} DROP COLUMN {$column}";
    }

    #[\Override]
    public function identityColumnSql(string $column, string $type): string
    {
        // Only INTEGER PRIMARY KEY aliases the rowid
        return "{$column} INTEGER PRIMARY KEY AUTOINCREMENT";
    }

    #[\Override]
    public function createSequenceSql(string $sequence, int $increment): ?string
    {
        return null;
    }

    #[\Override]
    public function dropSequenceSql(string $sequence): ?string
    {
        return null;
    }

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace(search: '"', replace: '""', subject: $identifier) . '"';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'sqlite';
    }
}

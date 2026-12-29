<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── PostgreSqlDialect ────────────────────────────────────────────────

/**
 * PostgreSQL vocabulary for schema tooling and upserts: the dialect
 * SchemaComparator, BulkOperator, OutboxWriter and MigrationRepository
 * default to.
 *
 * Types: VARCHAR(255), INTEGER, BIGINT, DOUBLE PRECISION, BOOLEAN,
 * TIMESTAMPTZ for every datetime key, JSONB, NUMERIC(18,4) and UUID with
 * gen_random_uuid() as default. Upserts use ON CONFLICT (…) DO NOTHING or
 * DO UPDATE SET col = EXCLUDED.col; identifiers are double-quoted. Aliases
 * such as int4/integer and timestamptz/timestamp with time zone compare as
 * equal.
 *
 * Preconditions: gen_random_uuid() is built in since PostgreSQL 13 (earlier
 * versions need pgcrypto).
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; it returns SQL text.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Schema\Dialect\PostgreSqlDialect;
 *
 * $dialect = new PostgreSqlDialect();
 *
 * assert($dialect->mapType('string', 80) === 'VARCHAR(80)');
 * assert($dialect->typesMatch('int4', 'INTEGER'));   // the catalog's alias is not a change
 * assert($dialect->upsertUpdateClause(['sku'], ['price'])
 *     === 'ON CONFLICT (sku) DO UPDATE SET price = EXCLUDED.price');
 * ```
 *
 * References: SPEC-001 §10.1, §12.
 *
 * @api
 */
final class PostgreSqlDialect implements Dialect
{
    private const TYPE_MAP = [
        'string'            => 'VARCHAR(255)',
        'int'               => 'INTEGER',
        'float'             => 'DOUBLE PRECISION',
        'bool'              => 'BOOLEAN',
        'DateTimeImmutable' => 'TIMESTAMPTZ',
        'DateTime'          => 'TIMESTAMPTZ',
        'json'              => 'JSONB',
        'decimal'           => 'NUMERIC(18,4)',
        'uuid'              => 'UUID',
        'uuid_strict'       => 'UUID',
        'text'              => 'TEXT',
        // The TypeRegistry keys #[Column] and PropertyTypeResolver produce
        'datetime'           => 'TIMESTAMPTZ',
        'datetime_immutable' => 'TIMESTAMPTZ',
        'datetimetz'         => 'TIMESTAMPTZ',
        'timestamp'          => 'TIMESTAMPTZ',
        'timestamptz'        => 'TIMESTAMPTZ',
        'integer'            => 'INTEGER',
        'bigint'             => 'BIGINT',
        'smallint'           => 'SMALLINT',
        'double'             => 'DOUBLE PRECISION',
        'boolean'            => 'BOOLEAN',
        'numeric'            => 'NUMERIC(18,4)',
        'money'              => 'NUMERIC(18,4)',
        'jsonb'              => 'JSONB',
        'array'              => 'JSONB',
        'varchar'            => 'VARCHAR(255)',
    ];

    // Bidirectional alias table — normalise both sides before comparison.
    private const ALIASES = [
        'CHARACTER VARYING'           => 'VARCHAR',
        'CHAR'                        => 'CHARACTER',
        'TIMESTAMP WITH TIME ZONE'    => 'TIMESTAMPTZ',
        'TIMESTAMP WITHOUT TIME ZONE' => 'TIMESTAMP',
        'DOUBLE PRECISION'            => 'FLOAT8',
        'REAL'                        => 'FLOAT4',
        'BOOLEAN'                     => 'BOOL',
        'INTEGER'                     => 'INT4',
        'BIGINT'                      => 'INT8',
        'SMALLINT'                    => 'INT2',
        'NUMERIC'                     => 'DECIMAL',
        'JSONB'                       => 'JSON',
    ];

    #[\Override]
    public function mapType(string $phpType, ?int $length = null): string
    {
        $base = self::TYPE_MAP[$phpType] ?? 'TEXT';

        if ($length !== null && str_starts_with($base, 'VARCHAR')) {
            return "VARCHAR({$length})";
        }

        return $base;
    }

    #[\Override]
    public function normaliseType(string $dbType): string
    {
        $upper = strtoupper(trim($dbType));
        // Strip precision from VARCHAR(n) → VARCHAR for comparison purposes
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
    public function uuidDefault(): string
    {
        return 'gen_random_uuid()';
    }

    #[\Override]
    public function jsonColumnType(): string
    {
        return 'JSONB';
    }

    #[\Override]
    public function timestampColumnType(): string
    {
        return 'TIMESTAMPTZ';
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
    public function nextSequenceValueSql(string $sequence): SqlFragment
    {
        // nextval() takes a regclass: the name travels as a value, never as SQL
        return SqlFragment::of('SELECT nextval(:sequence) AS id', ['sequence' => $sequence]);
    }

    // ── Catalog ──────────────────────────────────────────────────────────

    #[\Override]
    public function columnsSql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of(
            "SELECT column_name, data_type, is_nullable, column_default,
                    CASE WHEN is_identity = 'YES' OR column_default LIKE 'nextval(%' THEN 'YES' ELSE 'NO' END AS is_identity
             FROM information_schema.columns
             WHERE table_schema = :schema AND table_name = :table
             ORDER BY ordinal_position",
            ['schema' => $schema, 'table' => $table],
        );
    }

    #[\Override]
    public function indexesSql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of(
            'SELECT indexname AS index_name FROM pg_indexes WHERE schemaname = :schema AND tablename = :table',
            ['schema' => $schema, 'table' => $table],
        );
    }

    #[\Override]
    public function primaryKeySql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of(
            "SELECT kcu.column_name
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema AND kcu.table_name = tc.table_name
             WHERE tc.constraint_type = 'PRIMARY KEY' AND tc.table_schema = :schema AND tc.table_name = :table
             ORDER BY kcu.ordinal_position",
            ['schema' => $schema, 'table' => $table],
        );
    }

    #[\Override]
    public function tablesSql(string $schema): SqlFragment
    {
        return SqlFragment::of(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = :schema AND table_type = 'BASE TABLE' ORDER BY table_name",
            ['schema' => $schema],
        );
    }

    // ── DDL ──────────────────────────────────────────────────────────────

    #[\Override]
    public function createIndexSql(string $table, IndexMetadata $index): string
    {
        $type  = strtolower($index->type);
        $using = $type === 'btree' ? '' : " USING {$type}";

        return ($index->unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . "{$index->name} ON {$table}{$using} (" . implode(', ', $index->columns) . ')';
    }

    #[\Override]
    public function dropIndexSql(string $table, string $name): string
    {
        // An index lives in its table's schema
        $dot = strpos($table, '.');

        return 'DROP INDEX IF EXISTS ' . ($dot !== false ? substr(string: $table, offset: 0, length: $dot + 1) : '') . $name;
    }

    #[\Override]
    public function alterColumnTypeSql(string $table, string $column, string $type, bool $nullable): string
    {
        return "ALTER TABLE {$table} ALTER COLUMN {$column} TYPE {$type}";
    }

    #[\Override]
    public function dropColumnSql(string $table, string $column): string
    {
        return "ALTER TABLE {$table} DROP COLUMN IF EXISTS {$column}";
    }

    #[\Override]
    public function identityColumnSql(string $column, string $type): string
    {
        return "{$column} {$type} GENERATED BY DEFAULT AS IDENTITY";
    }

    #[\Override]
    public function createSequenceSql(string $sequence, int $increment): string
    {
        return "CREATE SEQUENCE IF NOT EXISTS {$sequence} INCREMENT BY {$increment}";
    }

    #[\Override]
    public function dropSequenceSql(string $sequence): string
    {
        return "DROP SEQUENCE IF EXISTS {$sequence}";
    }

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace(search: '"', replace: '""', subject: $identifier) . '"';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'pgsql';
    }
}

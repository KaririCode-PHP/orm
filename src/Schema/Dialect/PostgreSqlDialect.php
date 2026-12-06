<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Query\SqlFragment;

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
 * Example: `(new PostgreSqlDialect())->typesMatch('int4', 'INTEGER')  // true`
 *
 * References: SPEC-001 §10.1, §12.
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

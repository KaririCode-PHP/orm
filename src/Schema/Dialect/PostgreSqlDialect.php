<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;

// ── PostgreSqlDialect ────────────────────────────────────────────────

/**
 * PostgreSQL-specific DDL and type vocabulary.
 *
 * Covers the PostgreSQL 14+ type system including JSONB (binary JSON with
 * indexing support), TIMESTAMPTZ (timezone-aware timestamps), UUID (native
 * 16-byte type), and the gen_random_uuid() function available since pg 13
 * (pgcrypto extension required on earlier versions — use uuid-ossp instead).
 *
 * Advisory locking and RLS are handled by PostgreSqlTenantStrategy, not here.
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
        return preg_replace('/\(\d+(?:,\d+)?\)/', '', $upper) ?? $upper;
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
    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'pgsql';
    }
}

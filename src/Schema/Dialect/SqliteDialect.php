<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;

// ── SqliteDialect ────────────────────────────────────────────────────

/**
 * SQLite 3.35+ DDL and type vocabulary.
 *
 * SQLite uses dynamic type affinity rather than strict types. This dialect
 * maps PHP types to SQLite affinity-compatible declarations. Notable
 * differences from PostgreSQL:
 * - No UUID type: TEXT with ISO-format UUID strings
 * - No JSONB: TEXT (JSON validation is application-side)
 * - No TIMESTAMPTZ: TEXT in ISO 8601 format (UTC convention)
 * - No server-side UUID generation: application must supply values
 * - ON CONFLICT … DO NOTHING is supported natively (SQLite 3.24+)
 * - Double-quoted identifiers (ANSI compatible)
 *
 * Primary use: integration tests, local development, and embedded scenarios.
 * Not recommended for multi-tenant production environments where RLS or
 * connection pooling is required.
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
        'text'              => 'TEXT',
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
    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'sqlite';
    }
}

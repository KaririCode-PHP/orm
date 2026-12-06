<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;

// ── MySqlDialect ─────────────────────────────────────────────────────

/**
 * MySQL 8.0+ / MariaDB 10.5+ DDL and type vocabulary.
 *
 * Key differences from PostgreSQL:
 * - No native JSONB: uses JSON (stored as TEXT internally, schema-validated)
 * - No TIMESTAMPTZ: DATETIME columns store UTC by convention; timezone
 *   conversion is the application's responsibility
 * - UUID stored as CHAR(36) or BINARY(16); this dialect uses CHAR(36)
 *   for readability — use BINARY(16) + UUID_TO_BIN() for index performance
 * - ON DUPLICATE KEY UPDATE is the MySQL upsert idiom (no CONFLICT clause)
 * - Identifiers are backtick-quoted
 *
 * SchemaComparator introspects information_schema.columns which is supported
 * by MySQL 5.7+.
 */
final class MySqlDialect implements Dialect
{
    private const TYPE_MAP = [
        'string'            => 'VARCHAR(255)',
        'int'               => 'INT',
        'float'             => 'DOUBLE',
        'bool'              => 'TINYINT(1)',
        'DateTimeImmutable' => 'DATETIME',
        'DateTime'          => 'DATETIME',
        'json'              => 'JSON',
        'decimal'           => 'DECIMAL(18,4)',
        'uuid'              => 'CHAR(36)',
        'text'              => 'TEXT',
    ];

    private const ALIASES = [
        'INT'                    => 'INTEGER',
        'INT UNSIGNED'           => 'INTEGER',
        'BIGINT UNSIGNED'        => 'BIGINT',
        'TINYINT(1)'             => 'BOOLEAN',
        'DOUBLE'                 => 'DOUBLE PRECISION',
        'CHARACTER VARYING'      => 'VARCHAR',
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
        // MySQL's UUID() is non-deterministic and not recommended as a column default.
        // Application code should generate UUIDs (e.g. via ramsey/uuid) before INSERT.
        return null;
    }

    #[\Override]
    public function jsonColumnType(): string
    {
        return 'JSON';
    }

    #[\Override]
    public function timestampColumnType(): string
    {
        // MySQL has no timezone-aware column type. Store as UTC by convention.
        return 'DATETIME';
    }

    #[\Override]
    public function upsertIgnoreClause(string $conflictColumn): string
    {
        // MySQL upsert idiom — performs a no-op update on the conflict column.
        return "ON DUPLICATE KEY UPDATE {$conflictColumn} = {$conflictColumn}";
    }

    #[\Override]
    public function upsertUpdateClause(array $conflictColumns, array $updateColumns): string
    {
        // MySQL ignores $conflictColumns — checks ALL unique constraints by default.
        $sets = implode(', ', array_map(
            static fn(string $col) => "{$col} = VALUES({$col})",
            $updateColumns,
        ));
        return "ON DUPLICATE KEY UPDATE {$sets}";
    }

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'mysql';
    }
}

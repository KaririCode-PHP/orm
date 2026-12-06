<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Query\SqlFragment;

// ── MySqlDialect ─────────────────────────────────────────────────────

/**
 * MySQL 8 and MariaDB 10.5+ vocabulary for schema tooling and upserts.
 *
 * Types: VARCHAR(255), INT, BIGINT, DOUBLE, TINYINT(1) for booleans,
 * DATETIME(6) for every datetime key (no timezone type; microseconds kept,
 * as the ORM writes them), JSON, DECIMAL(18,4)
 * and CHAR(36) for UUIDs, which have no server default. Upserts use
 * ON DUPLICATE KEY UPDATE, which checks every unique key and ignores the
 * conflict columns; identifiers are quoted with backticks.
 *
 * Preconditions: DATETIME keeps no offset, so it holds the UTC text the ORM
 * writes, and Connection sets time_zone to '+00:00' so CURRENT_TIMESTAMP
 * agrees. SchemaComparator reads information_schema with the entity's
 * schema, which MySQL calls the database.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; it returns SQL text.
 *
 * Example: `$dialect->upsertIgnoreClause('event_id')` gives
 * `ON DUPLICATE KEY UPDATE event_id = event_id`.
 *
 * References: SPEC-001 §10.1, §12.
 */
final class MySqlDialect implements Dialect
{
    private const TYPE_MAP = [
        'string'            => 'VARCHAR(255)',
        'int'               => 'INT',
        'float'             => 'DOUBLE',
        'bool'              => 'TINYINT(1)',
        'DateTimeImmutable' => 'DATETIME(6)',
        'DateTime'          => 'DATETIME(6)',
        'json'              => 'JSON',
        'decimal'           => 'DECIMAL(18,4)',
        'uuid'              => 'CHAR(36)',
        'text'              => 'TEXT',
        // The TypeRegistry keys #[Column] and PropertyTypeResolver produce
        'datetime'           => 'DATETIME(6)',
        'datetime_immutable' => 'DATETIME(6)',
        'datetimetz'         => 'DATETIME(6)',
        'timestamp'          => 'DATETIME(6)',
        'timestamptz'        => 'DATETIME(6)',
        'integer'            => 'INT',
        'bigint'             => 'BIGINT',
        'smallint'           => 'SMALLINT',
        'double'             => 'DOUBLE',
        'boolean'            => 'TINYINT(1)',
        'numeric'            => 'DECIMAL(18,4)',
        'money'              => 'DECIMAL(18,4)',
        'jsonb'              => 'JSON',
        'array'              => 'JSON',
        'varchar'            => 'VARCHAR(255)',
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
        // No zone-aware type: DATETIME(6) holds the UTC text with microseconds
        return 'DATETIME(6)';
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
    public function nextSequenceValueSql(string $sequence): SqlFragment
    {
        // NEXTVAL() takes an identifier: each part of a qualified name is quoted
        $quoted = implode('.', array_map($this->quoteIdentifier(...), explode('.', $sequence)));

        return SqlFragment::of("SELECT NEXTVAL({$quoted}) AS id");
    }

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace(search: '`', replace: '``', subject: $identifier) . '`';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'mysql';
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Query\SqlFragment;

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
 *
 * @internal
 */
final class MySqlDialect implements Dialect
{
    /** The catalog's schema condition: the mapping's 'public' means the current database. */
    private const string SCHEMA = "COALESCE(NULLIF(:schema, 'public'), DATABASE())";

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
        'uuid_strict'       => 'CHAR(36)',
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

    // ── Catalog ──────────────────────────────────────────────────────────

    #[\Override]
    public function columnsSql(string $schema, string $table): SqlFragment
    {
        // MySQL 8 labels information_schema columns in capitals: every one is aliased
        return SqlFragment::of(
            "SELECT COLUMN_NAME AS column_name, DATA_TYPE AS data_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default,
                    CASE WHEN EXTRA LIKE '%auto_increment%' THEN 'YES' ELSE 'NO' END AS is_identity
             FROM information_schema.columns
             WHERE TABLE_SCHEMA = " . self::SCHEMA . " AND TABLE_NAME = :table
             ORDER BY ORDINAL_POSITION",
            ['schema' => $schema, 'table' => $table],
        );
    }

    #[\Override]
    public function indexesSql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of(
            'SELECT DISTINCT INDEX_NAME AS index_name FROM information_schema.statistics WHERE TABLE_SCHEMA = ' . self::SCHEMA . ' AND TABLE_NAME = :table',
            ['schema' => $schema, 'table' => $table],
        );
    }

    #[\Override]
    public function primaryKeySql(string $schema, string $table): SqlFragment
    {
        return SqlFragment::of(
            "SELECT COLUMN_NAME AS column_name FROM information_schema.key_column_usage
             WHERE CONSTRAINT_NAME = 'PRIMARY' AND TABLE_SCHEMA = " . self::SCHEMA . " AND TABLE_NAME = :table
             ORDER BY ORDINAL_POSITION",
            ['schema' => $schema, 'table' => $table],
        );
    }

    #[\Override]
    public function tablesSql(string $schema): SqlFragment
    {
        return SqlFragment::of(
            "SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE TABLE_SCHEMA = " . self::SCHEMA . " AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
            ['schema' => $schema],
        );
    }

    // ── DDL ──────────────────────────────────────────────────────────────

    #[\Override]
    public function createIndexSql(string $table, IndexMetadata $index): string
    {
        // InnoDB indexes are B-trees; HASH is the one other kind MySQL accepts
        $using = strtolower($index->type) === 'hash' ? ' USING HASH' : '';

        return ($index->unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . "{$index->name} ON {$table} (" . implode(', ', $index->columns) . "){$using}";
    }

    #[\Override]
    public function dropIndexSql(string $table, string $name): string
    {
        return "DROP INDEX {$name} ON {$table}";
    }

    #[\Override]
    public function alterColumnTypeSql(string $table, string $column, string $type, bool $nullable): string
    {
        return "ALTER TABLE {$table} MODIFY COLUMN {$column} {$type}" . ($nullable ? ' NULL' : ' NOT NULL');
    }

    #[\Override]
    public function dropColumnSql(string $table, string $column): string
    {
        return "ALTER TABLE {$table} DROP COLUMN {$column}";
    }

    #[\Override]
    public function identityColumnSql(string $column, string $type): string
    {
        return "{$column} {$type} NOT NULL AUTO_INCREMENT";
    }

    #[\Override]
    public function createSequenceSql(string $sequence, int $increment): string
    {
        // MariaDB 10.3+; MySQL has no sequences and fails the statement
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
        return '`' . str_replace(search: '`', replace: '``', subject: $identifier) . '`';
    }

    #[\Override]
    public function driverName(): string
    {
        return 'mysql';
    }
}

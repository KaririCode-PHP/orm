<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract\Schema;

// ── Dialect ──────────────────────────────────────────────────────────

/**
 * Abstracts database-specific DDL and type vocabulary from SchemaComparator.
 *
 * Each dialect implementation knows:
 * - How to map PHP types to that database's column types
 * - How to normalise the type strings returned by information_schema
 * - How to emit the correct DDL for UUIDs, JSON, timestamps, and upsert
 * - Whether the database supports native features like JSONB or UUID columns
 *
 * ADR-ORM-014 §2: SchemaComparator receives the Dialect via constructor injection.
 * OutboxWriter receives the same Dialect to remain portable across databases.
 */
interface Dialect
{
    /**
     * Maps a PHP type (or pseudo-type) to the target database column type.
     *
     * Pseudo-types: 'uuid', 'json', 'decimal', 'text'
     * PHP types: 'string', 'int', 'float', 'bool', 'DateTimeImmutable', 'DateTime'
     *
     * @param int|null $length Optional precision/length hint (e.g. for VARCHAR)
     */
    public function mapType(string $phpType, ?int $length = null): string;

    /**
     * Normalises a type string returned by information_schema to a canonical form
     * comparable with the output of mapType().
     *
     * Example (PostgreSQL): 'character varying' → 'VARCHAR(255)'
     * Example (MySQL): 'int unsigned' → 'INTEGER'
     */
    public function normaliseType(string $dbType): string;

    /**
     * Returns true when the two type strings represent the same column type,
     * accounting for dialect aliases and optional precision suffixes.
     */
    public function typesMatch(string $liveType, string $mappedType): bool;

    /**
     * Returns the DDL expression for a UUID primary key default value,
     * or null if the database does not support server-side UUID generation.
     *
     * PostgreSQL: 'gen_random_uuid()'
     * MySQL 8: 'UUID()'  (non-transactional — callers should prefer app-side)
     * SQLite: null       (application must supply the value)
     */
    public function uuidDefault(): ?string;

    /**
     * Returns the column type for arbitrary JSON storage.
     *
     * PostgreSQL: 'JSONB'  (indexed, binary)
     * MySQL 8+: 'JSON'
     * SQLite: 'TEXT'
     */
    public function jsonColumnType(): string;

    /**
     * Returns the column type for timezone-aware timestamps.
     *
     * PostgreSQL: 'TIMESTAMPTZ'
     * MySQL: 'DATETIME'  (UTC convention; no native tz storage)
     * SQLite: 'TEXT'     (ISO-8601 strings)
     */
    public function timestampColumnType(): string;

    /**
     * Returns the INSERT … ON CONFLICT fragment for idempotent inserts,
     * or null when the dialect does not support this natively.
     *
     * Used by OutboxWriter for event deduplication.
     *
     * PostgreSQL: 'ON CONFLICT (event_id) DO NOTHING'
     * MySQL 8: 'ON DUPLICATE KEY UPDATE event_id = event_id'
     * SQLite: 'ON CONFLICT (event_id) DO NOTHING'
     * null: callers fall back to SELECT-then-INSERT
     */
    public function upsertIgnoreClause(string $conflictColumn): ?string;

    /**
     * Returns the ON CONFLICT … DO UPDATE fragment for upsert semantics.
     *
     * Generates the "insert or update" clause appended after the VALUES list.
     *
     * PostgreSQL: ON CONFLICT (email) DO UPDATE SET name = EXCLUDED.name, ...
     * MySQL:      ON DUPLICATE KEY UPDATE name = VALUES(name), ...
     * SQLite:     ON CONFLICT (email) DO UPDATE SET name = EXCLUDED.name, ...
     *
     * @param list<string> $conflictColumns  columns forming the unique constraint
     * @param list<string> $updateColumns    columns to SET on conflict
     */
    public function upsertUpdateClause(array $conflictColumns, array $updateColumns): string;

    /**
     * Quotes an identifier (table name, column name) for safe embedding in SQL.
     *
     * PostgreSQL/SQLite: "identifier"
     * MySQL: `identifier`
     */
    public function quoteIdentifier(string $identifier): string;

    /**
     * Returns the database driver name as a lowercase string.
     * Used for informational/logging purposes.
     *
     * Examples: 'pgsql', 'mysql', 'sqlite'
     */
    public function driverName(): string;
}

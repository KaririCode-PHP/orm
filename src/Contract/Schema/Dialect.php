<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract\Schema;

use KaririCode\ORM\Core\Mapping\IndexMetadata;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── Dialect ──────────────────────────────────────────────────────────

/**
 * Database vocabulary for schema tooling, upserts and sequences: type
 * mapping and normalization, identifier quoting, the ON CONFLICT-style
 * clauses, the query that takes a sequence's next value, the catalog
 * queries that read a live schema and the DDL migrations write.
 *
 * SchemaComparator uses it to compare live columns with the mapping
 * (typesMatch() treats aliases such as int4/integer as equal),
 * BulkOperator and OutboxWriter take their upsert clauses from it, and
 * SequenceGenerator its sequence query. Shipped for PostgreSQL, MySQL and
 * SQLite.
 *
 * The catalog queries (columnsSql(), indexesSql(), primaryKeySql(),
 * tablesSql()) return rows under the lowercase names their docblocks give,
 * whatever the database's own catalog calls them: information_schema on
 * PostgreSQL and MySQL (where the 'public' schema means the current
 * database), the pragma functions on SQLite.
 *
 * Preconditions: upsertIgnoreClause() may return null when the database has
 * no ignore form; callers then insert without one. nextSequenceValueSql(),
 * createSequenceSql(), dropSequenceSql() and alterColumnTypeSql() return
 * null when the database cannot do it (SQLite).
 *
 * Thread-safety: implementations are stateless.
 *
 * Side effects: none; it returns strings.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Schema\Dialect\PostgreSqlDialect;
 *
 * $dialect = new PostgreSqlDialect();
 *
 * $clause = $dialect->upsertUpdateClause(['sku'], ['price']);
 *
 * assert($clause === 'ON CONFLICT (sku) DO UPDATE SET price = EXCLUDED.price');
 * ```
 *
 * References: SPEC-001 §10.1, §12.
 *
 * @api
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
     * The DDL default expression of a UUID primary key, or null when the
     * database cannot generate UUIDs server-side.
     *
     * PostgreSQL: 'gen_random_uuid()'
     * MySQL 8: 'UUID()'  (non-transactional — callers should prefer app-side)
     * SQLite: null       (application must supply the value)
     */
    public function uuidDefault(): ?string;

    /**
     * The column type for arbitrary JSON.
     *
     * PostgreSQL: 'JSONB'  (indexed, binary)
     * MySQL 8+: 'JSON'
     * SQLite: 'TEXT'
     */
    public function jsonColumnType(): string;

    /**
     * The column type for timestamps (timezone-aware where the database has one).
     *
     * PostgreSQL: 'TIMESTAMPTZ'
     * MySQL: 'DATETIME(6)'  (holds the UTC text; no native tz storage)
     * SQLite: 'TEXT'     (ISO-8601 strings)
     */
    public function timestampColumnType(): string;

    /**
     * The clause that makes an INSERT ignore a conflict on the column, or
     * null when the dialect has none.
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
     * The clause that turns a conflicting INSERT into an UPDATE of the given columns.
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
     * The query that returns the sequence's next value in a column named id,
     * or null when the database has no sequences.
     *
     * PostgreSQL: SELECT nextval(:sequence) AS id  (the name is bound)
     * MySQL:      SELECT NEXTVAL(`sequence`) AS id (MariaDB 10.3+; MySQL has
     *             no sequences and fails the call)
     * SQLite:     null
     */
    public function nextSequenceValueSql(string $sequence): ?SqlFragment;

    // ── Catalog ──────────────────────────────────────────────────────────

    /**
     * The live columns of a table, in order: column_name, data_type,
     * is_nullable ('YES' or 'NO'), column_default (nullable) and is_identity
     * ('YES' when the database generates the value: a serial or identity
     * column, AUTO_INCREMENT, SQLite's INTEGER PRIMARY KEY).
     */
    public function columnsSql(string $schema, string $table): SqlFragment;

    /** The index names of a table: index_name. */
    public function indexesSql(string $schema, string $table): SqlFragment;

    /** The primary key columns of a table, in key order: column_name. */
    public function primaryKeySql(string $schema, string $table): SqlFragment;

    /** The base tables of a schema, by name: table_name. */
    public function tablesSql(string $schema): SqlFragment;

    // ── DDL ──────────────────────────────────────────────────────────────

    /**
     * CREATE [UNIQUE] INDEX of $index on $table, with its method ('btree',
     * 'hash', 'gin' …) where the database supports it, otherwise its default.
     */
    public function createIndexSql(string $table, IndexMetadata $index): string;

    public function dropIndexSql(string $table, string $name): string;

    /** The statement that changes a column's type, or null when the database cannot do it in place. */
    public function alterColumnTypeSql(string $table, string $column, string $type, bool $nullable): ?string;

    public function dropColumnSql(string $table, string $column): string;

    /** The definition of a database-generated integer id column in CREATE TABLE. */
    public function identityColumnSql(string $column, string $type): string;

    /** CREATE SEQUENCE IF NOT EXISTS with the increment, or null without sequences. */
    public function createSequenceSql(string $sequence, int $increment): ?string;

    public function dropSequenceSql(string $sequence): ?string;

    /**
     * Quotes an identifier (table name, column name) for safe embedding in SQL.
     *
     * PostgreSQL/SQLite: "identifier"
     * MySQL: `identifier`
     */
    public function quoteIdentifier(string $identifier): string;

    /**
     * The PDO driver name: pgsql, mysql or sqlite.
     * Used for informational/logging purposes.
     *
     * Examples: 'pgsql', 'mysql', 'sqlite'
     */
    public function driverName(): string;
}

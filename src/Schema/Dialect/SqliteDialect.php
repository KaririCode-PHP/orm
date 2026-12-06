<?php

declare(strict_types=1);

namespace KaririCode\ORM\Schema\Dialect;

use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Query\SqlFragment;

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

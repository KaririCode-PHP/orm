<?php

declare(strict_types=1);

namespace KaririCode\ORM\Migration;

use KaririCode\ORM\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Schema\Dialect\MySqlDialect;
use KaririCode\ORM\Schema\Dialect\PostgreSqlDialect;
use KaririCode\ORM\Schema\Dialect\SqliteDialect;

// ── MigrationRepository ──────────────────────────────────────────────

/**
 * The _orm_migrations log: which versions are applied, when, and their
 * descriptions.
 *
 * ensureTable() creates it if missing, with the dialect's timestamp type
 * (TIMESTAMPTZ, DATETIME or TEXT) and default (NOW(), or datetime('now') on
 * SQLite); the dialect defaults from the connection's driver.
 * appliedVersions() returns versions in ascending order. The table is not
 * tenant-scoped.
 *
 * Preconditions: call ensureTable() before the other methods
 * (MigrationExecutor does).
 *
 * Thread-safety: stateless.
 *
 * Side effects: DDL and writes on _orm_migrations.
 *
 * Example: `(new MigrationRepository($connection))->isApplied($migration)`
 *
 * References: SPEC-001 §10.3.
 */
final class MigrationRepository
{
    private const TABLE = '_orm_migrations';

    private readonly Dialect $dialect;

    public function __construct(
        private readonly DatabaseConnection $connection,
        ?Dialect $dialect = null,
    ) {
        // Default follows the connection's driver instead of assuming PostgreSQL
        $this->dialect = $dialect ?? match ($connection->driverName()) {
            'mysql'  => new MySqlDialect(),
            'sqlite' => new SqliteDialect(),
            default  => new PostgreSqlDialect(),
        };
    }

    public function ensureTable(): void
    {
        $tsType   = $this->dialect->timestampColumnType();
        $tsDefault = $this->dialect->driverName() === 'sqlite'
            ? "DEFAULT (datetime('now'))"
            : 'DEFAULT NOW()';

        $this->connection->execute(
            "CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
                version     VARCHAR(30)  NOT NULL PRIMARY KEY,
                description TEXT         NOT NULL DEFAULT '',
                applied_at  {$tsType}    NOT NULL {$tsDefault}
            )",
            [],
        );
    }

    public function markApplied(Migration $migration): void
    {
        $this->connection->execute(
            "INSERT INTO " . self::TABLE . " (version, description) VALUES (:v, :d)",
            ['v' => $migration->version(), 'd' => $migration->description()],
        );
    }

    public function markReverted(Migration $migration): void
    {
        $this->connection->execute(
            "DELETE FROM " . self::TABLE . " WHERE version = :v",
            ['v' => $migration->version()],
        );
    }

    /** @return list<string> applied version strings */
    public function appliedVersions(): array
    {
        $rows = $this->connection->fetchAll(
            "SELECT version FROM " . self::TABLE . " ORDER BY version",
            [],
        );
        return array_map(
            static fn(mixed $version): string => ScalarValue::string($version, 'version'),
            array_column($rows, 'version'),
        );
    }

    public function isApplied(Migration $migration): bool
    {
        $row = $this->connection->fetchOne(
            "SELECT 1 FROM " . self::TABLE . " WHERE version = :v",
            ['v' => $migration->version()],
        );
        return $row !== null;
    }
}

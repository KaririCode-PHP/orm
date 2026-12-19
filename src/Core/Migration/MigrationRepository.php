<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Migration;

use KaririCode\ORM\Core\Hydration\TypeConverter\ScalarValue;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Contract\Schema\Dialect;
use KaririCode\ORM\Core\Schema\Dialect\DialectResolver;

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
 *
 * @api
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
        $this->dialect = $dialect ?? DialectResolver::forDriver($connection->driverName());
    }

    /** Read-only catalog probe for migration planning on an empty database. */
    public function exists(): bool
    {
        $sql = match ($this->connection->driverName()) {
            'pgsql' => "SELECT 1 WHERE to_regclass('_orm_migrations') IS NOT NULL",
            'mysql' => "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '_orm_migrations'",
            default => "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '_orm_migrations'",
        };

        return $this->connection->fetchOne($sql) !== null;
    }

    public function ensureTable(): void
    {
        $tsType   = $this->dialect->timestampColumnType();
        $tsDefault = match ($this->dialect->driverName()) {
            'sqlite' => "DEFAULT (datetime('now'))",
            'mysql' => 'DEFAULT CURRENT_TIMESTAMP(6)',
            default => 'DEFAULT NOW()',
        };

        $this->connection->execute(
            "CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
                version     VARCHAR(30)  NOT NULL PRIMARY KEY,
                description TEXT         NOT NULL,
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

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
 * appliedVersions() returns versions in ascending order; lastApplied() the
 * one that was applied last, which a migration that arrives late can make a
 * lower one. The table is not tenant-scoped.
 *
 * Preconditions: call ensureTable() before the other methods
 * (MigrationExecutor does).
 *
 * Thread-safety: stateless.
 *
 * Side effects: DDL and writes on _orm_migrations.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\Migration;
 * use KaririCode\ORM\Core\Migration\MigrationRepository;
 *
 * final class AddOrderNote implements Migration
 * {
 *     public function version(): string { return '20261206_100000_000000'; }
 *     public function description(): string { return 'Add a note to orders'; }
 *
 *     public function up(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders ADD COLUMN note TEXT');
 *     }
 *
 *     public function down(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders DROP COLUMN note');
 *     }
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER)');
 *
 * $history = new MigrationRepository($db);
 * $history->ensureTable();
 * assert(!$history->isApplied(new AddOrderNote()));
 *
 * $history->markApplied(new AddOrderNote());
 * assert($history->appliedVersions() === ['20261206_100000_000000']);
 * assert($history->lastApplied() === '20261206_100000_000000');
 * ```
 *
 * References: SPEC-001 §10.3; ADR-023; SQLite, "Rowid Tables".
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

    /**
     * The version that was applied last, or null when none is.
     *
     * By applied_at, the clock of the database server, and then by version, the order of one run. The applied_at of
     * SQLite has whole seconds, so its rows are read by rowid, which grows with each insert.
     */
    public function lastApplied(): ?string
    {
        $order = $this->connection->driverName() === 'sqlite' ? 'rowid DESC' : 'applied_at DESC, version DESC';
        $rows  = $this->connection->fetchAll("SELECT version FROM " . self::TABLE . " ORDER BY {$order} LIMIT 1", []);

        return $rows === [] ? null : ScalarValue::string($rows[0]['version'] ?? null, 'version');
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

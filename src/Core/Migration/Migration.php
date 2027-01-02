<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Migration;

use KaririCode\ORM\Contract\DatabaseConnection;

// ── Migration ────────────────────────────────────────────────────────

/**
 * One versioned schema change with its reversal, applied by
 * MigrationExecutor; MigrationGenerator writes classes that implement it.
 *
 * The executor runs up() or down() inside a transaction and records the
 * version in the same one. It applies migrations in the order of their
 * version strings, and reverts the one that was applied last.
 *
 * Preconditions: versions sort in the order to apply (the generator uses
 * Ymd_His_u in UTC), and no two migrations share one; up() and down() never
 * begin, commit or roll back. On MySQL each DDL statement commits implicitly,
 * so a failed migration may be partly applied.
 *
 * Thread-safety: implementations are stateless.
 *
 * Side effects: the schema changes of up() and down().
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\Migration;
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
 * $migration = new AddOrderNote();
 * $migration->up($db);
 *
 * assert($db->execute("INSERT INTO orders (id, note) VALUES (1, 'gift wrap')") === 1);
 * ```
 *
 * References: SPEC-001 §10.3.
 *
 * @api
 */
interface Migration
{
    public function version(): string;

    public function description(): string;

    /** Applies the migration. */
    public function up(DatabaseConnection $connection): void;

    /** Reverses the migration. May throw if irreversible. */
    public function down(DatabaseConnection $connection): void;
}

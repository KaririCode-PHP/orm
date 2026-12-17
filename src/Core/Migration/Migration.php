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
 * version in the same one, ordering migrations by version string.
 *
 * Preconditions: versions sort in the order to apply (the generator uses
 * Ymd_His_u in UTC); up() and down() never begin, commit or roll back. On MySQL each
 * DDL statement commits implicitly, so a failed migration may be partly
 * applied.
 *
 * Thread-safety: implementations are stateless.
 *
 * Side effects: the schema changes of up() and down().
 *
 * Example:
 *
 *     public function up(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders ADD COLUMN note TEXT', []);
 *     }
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

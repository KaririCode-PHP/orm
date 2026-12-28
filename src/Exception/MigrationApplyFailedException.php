<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationApplyFailedException ────────────────────────────────────

/**
 * A migration that could not be applied; the database error is the previous
 * exception.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5293 (OrmCode::MigrationApplyFailed).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\Migration;
 * use KaririCode\ORM\Core\Migration\MigrationExecutor;
 * use KaririCode\ORM\Core\Migration\MigrationRepository;
 * use KaririCode\ORM\Exception\MigrationApplyFailedException;
 *
 * final class AddOrderNote implements Migration
 * {
 *     public function version(): string { return '20261206_100000_000000'; }
 *     public function description(): string { return 'Add a note to orders'; }
 *     public function up(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('ALTER TABLE orders ADD COLUMN note TEXT');
 *     }
 *     public function down(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('SELECT 1');
 *     }
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $executor = new MigrationExecutor($db, new MigrationRepository($db));
 *
 * try {
 *     $executor->migrate([new AddOrderNote()]);   // there is no orders table
 * } catch (MigrationApplyFailedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->version === '20261206_100000_000000');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MigrationApplyFailedException extends RuntimeBase implements MigrationException
{
    /** The migration version. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationApplyFailed, message: $message, previous: $previous);
    }

    public static function atVersion(string $version, ?\Throwable $previous = null): self
    {
        $failure = new self(message: "Migration {$version} could not be applied.", previous: $previous);
        $failure->version = $version;

        return $failure;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationNotFoundException ───────────────────────────────────────

/**
 * An applied migration version with no Migration object to revert it.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5295 (OrmCode::MigrationNotFound).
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
 * use KaririCode\ORM\Exception\MigrationNotFoundException;
 *
 * final class AddOrderNote implements Migration
 * {
 *     public function version(): string { return '20261206_100000_000000'; }
 *     public function description(): string { return 'Add a note to orders'; }
 *     public function up(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('SELECT 1');
 *     }
 *     public function down(DatabaseConnection $connection): void
 *     {
 *         $connection->execute('SELECT 1');
 *     }
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $executor = new MigrationExecutor($db, new MigrationRepository($db));
 * $executor->migrate([new AddOrderNote()]);
 *
 * try {
 *     $executor->rollback([]);   // the applied version's class is gone
 * } catch (MigrationNotFoundException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->version === '20261206_100000_000000');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MigrationNotFoundException extends RuntimeBase implements MigrationException
{
    /** The migration version. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationNotFound, message: $message, previous: $previous);
    }

    public static function forVersion(string $version): self
    {
        $failure = new self("Applied migration {$version} has no matching Migration object.");
        $failure->version = $version;

        return $failure;
    }
}

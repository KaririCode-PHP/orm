<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationLockNotAcquiredException ────────────────────────────────

/**
 * A migration lock another session held past the timeout.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5291 (OrmCode::MigrationLockNotAcquired).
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
 * use KaririCode\ORM\Core\Migration\MigrationExecutor;
 * use KaririCode\ORM\Exception\MigrationLockNotAcquiredException;
 *
 * // MigrationExecutor raises it on PostgreSQL or MySQL, so the factory stands in for the server
 * try {
 *     throw MigrationLockNotAcquiredException::heldBy(MigrationExecutor::LOCK_NAME);
 * } catch (MigrationLockNotAcquiredException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->lockKey === 'kariricode_orm_migrations');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MigrationLockNotAcquiredException extends RuntimeBase implements MigrationException
{
    /** The lock key another session held. */
    public private(set) string $lockKey = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationLockNotAcquired, message: $message, previous: $previous);
    }

    /** $lockKey names the advisory lock (PostgreSQL key or MySQL lock name), never a value from the schema. */
    public static function heldBy(string $lockKey): self
    {
        $failure = new self("Another session held the migration lock ({$lockKey}) past the timeout.");
        $failure->lockKey = $lockKey;

        return $failure;
    }
}

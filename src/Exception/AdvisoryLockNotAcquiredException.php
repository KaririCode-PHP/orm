<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── AdvisoryLockNotAcquiredException ─────────────────────────────────

/**
 * An advisory lock another session held past the timeout.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TransactionException, one
 * `catch` for its block.
 * Family Runtime; code 5234 (OrmCode::AdvisoryLockNotAcquired).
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
 * use KaririCode\ORM\Contract\Connection\TenantStrategy;
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 * use KaririCode\ORM\Exception\AdvisoryLockNotAcquiredException;
 *
 * // A strategy that reports the lock as held by another session
 * $strategy = new class implements TenantStrategy {
 *     public function activate(DatabaseConnection $connection, string $tenantId): void
 *     {
 *
 *     }
 *     public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
 *     {
 *         return false;
 *     }
 *     public function tryAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
 *     {
 *         return false;
 *     }
 *     public function releaseAdvisoryLocks(DatabaseConnection $connection): void {}
 *     public function requiresTransactionForActivation(): bool { return false; }
 *     public function tenantWhereFragment(
 *         string $tenantId, string $tenantColumn = 'tenant_id',
 *     ): ?SqlFragment
 *     {
 *         return null;
 *     }
 * };
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: $strategy);
 *
 * $db->beginTransaction();
 *
 * try {
 *     $db->acquireAdvisoryLock(42);
 * } catch (AdvisoryLockNotAcquiredException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->lockKey === 42);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class AdvisoryLockNotAcquiredException extends RuntimeBase implements TransactionException
{
    /** The lock key another session held. */
    public private(set) int $lockKey = 0;

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::AdvisoryLockNotAcquired, message: $message, previous: $previous);
    }

    public static function heldElsewhere(int $lockKey): self
    {
        $failure = new self("Advisory lock {$lockKey} was not acquired before the timeout; another session holds it.");
        $failure->lockKey = $lockKey;

        return $failure;
    }
}

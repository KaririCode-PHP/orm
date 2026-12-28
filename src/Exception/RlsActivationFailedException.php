<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── RlsActivationFailedException ─────────────────────────────────────

/**
 * A row-level-security tenant the database refused to activate; the database
 * error is the previous exception.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements TenancyException, one `catch`
 * for its block.
 * Family Runtime; code 5272 (OrmCode::RlsActivationFailed).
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
 * use KaririCode\ORM\Exception\RlsActivationFailedException;
 *
 * // A strategy whose database refuses the tenant
 * $strategy = new class implements TenantStrategy {
 *     public function activate(DatabaseConnection $connection, string $tenantId): void
 *     {
 *         throw new RuntimeException('permission denied to set parameter');
 *     }
 *     public function acquireAdvisoryLock(DatabaseConnection $connection, int $lockKey): bool
 *     {
 *         return true;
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
 * try {
 *     $db->setTenantId('acme');
 * } catch (RlsActivationFailedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->tenantId === 'acme');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class RlsActivationFailedException extends RuntimeBase implements TenancyException
{
    /** The tenant the database could not activate. */
    public private(set) string $tenantId = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::RlsActivationFailed, message: $message, previous: $previous);
    }

    /** The tenant identifier is not echoed (E-047). */
    public static function forTenant(string $tenantId, ?\Throwable $previous = null): self
    {
        $failure = new self(message: 'Row-level-security tenant activation failed.', previous: $previous);
        $failure->tenantId = $tenantId;

        return $failure;
    }
}

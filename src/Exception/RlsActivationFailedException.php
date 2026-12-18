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
 * Example: `$connection->beginTransaction()` with a tenant set, when the
 * strategy cannot set it on the database, throws forTenant('acme', $e).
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

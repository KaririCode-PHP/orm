<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * The requested operation cannot guarantee tenant isolation.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw TenantBoundaryException::denied();`
 * References: ADR-022.
 *
 * @api
 */
final class TenantBoundaryException extends RuntimeBase implements TenancyException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::TenantBoundary, message: $message);
    }

    public static function denied(): self
    {
        return new self('The requested operation cannot guarantee tenant isolation.');
    }
}

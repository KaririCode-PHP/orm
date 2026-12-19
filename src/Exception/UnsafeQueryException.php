<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * The query contains an unsupported operator, expression or conflicting binding.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw UnsafeQueryException::rejected();`
 * References: ADR-022.
 *
 * @api
 */
final class UnsafeQueryException extends RuntimeBase implements QueryDefinitionException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::UnsafeQuery, message: $message);
    }

    public static function rejected(): self
    {
        return new self('The query contains an unsupported operator, expression or conflicting binding.');
    }
}

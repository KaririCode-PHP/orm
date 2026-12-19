<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * Constructor hydration requires a final readonly entity with public promoted columns and an assigned id.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw UnsafeConstructorMappingException::unsupported();`
 * References: ADR-022.
 *
 * @api
 */
final class UnsafeConstructorMappingException extends RuntimeBase implements MappingException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::UnsafeConstructorMapping, message: $message);
    }

    public static function unsupported(): self
    {
        return new self('Constructor hydration requires a final readonly entity with public promoted columns and an assigned id.');
    }
}

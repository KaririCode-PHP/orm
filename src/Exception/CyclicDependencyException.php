<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * A cycle in the foreign key graph prevents a safe write order.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw CyclicDependencyException::detected();`
 * References: ADR-022.
 *
 * @api
 */
final class CyclicDependencyException extends RuntimeBase implements MappingException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::CyclicDependency, message: $message);
    }

    public static function detected(): self
    {
        return new self('A cycle in the foreign key graph prevents a safe write order.');
    }
}

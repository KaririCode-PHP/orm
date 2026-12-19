<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

/**
 * The entity is absent from the compiled metadata. Rebuild the deployment artifact.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw MissingCompiledMappingException::onLookup();`
 * References: ADR-022.
 *
 * @api
 */
final class MissingCompiledMappingException extends RuntimeBase implements MappingException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: OrmCode::MissingCompiledMapping, message: $message);
    }

    public static function onLookup(): self
    {
        return new self('The entity is absent from the compiled metadata. Rebuild the deployment artifact.');
    }
}

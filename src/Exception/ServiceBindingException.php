<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ContainerException as ContainerBase;

// ── ServiceBindingException ──────────────────────────────────────────

/**
 * A container wired by OrmServiceProvider resolved one of the ORM's
 * services, or a service the ORM reads from it, to a value of the wrong
 * type.
 *
 * Family ContainerFailure; code 5361.
 *
 * Preconditions: the message names the service id, a class or interface
 * name from the wiring, never a value.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: a ConnectionConfig closure that returns something else throws
 * invalidBinding() when the connection is first resolved.
 *
 * References: ADR-019, ADR-020; Spec V4.3.3 §8.4; SPEC-001 §13.
 *
 * @since 5.0.0
 *
 * @api
 */
final class ServiceBindingException extends ContainerBase implements OrmException
{
    public static function invalidBinding(string $id): self
    {
        return new self(OrmCode::InvalidBinding, "The container resolves {$id} to a value that is not an instance of it.");
    }
}

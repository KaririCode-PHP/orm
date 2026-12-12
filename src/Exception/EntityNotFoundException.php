<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\NotFoundException as NotFoundBase;

// ── EntityNotFoundException ──────────────────────────────────────────

/**
 * Repository::get() found no entity for an id; find() returns null instead
 * (E-036).
 *
 * Family NotFound; code 5241 (byId); 5242 (bySpecification) is reserved and
 * not thrown by the ORM.
 *
 * Preconditions: the message names the class, never the id.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$orders->get('missing')` throws byId().
 *
 * References: Spec V4.3.3 §8.4, E-036, E-047; SPEC-001 §5.1.
 *
 * @since 4.7.0
 *
 * @api
 */
final class EntityNotFoundException extends NotFoundBase implements OrmException
{
    /** The identifier is not echoed (E-047). */
    public static function byId(string $class, mixed $id): self
    {
        return new self(OrmCode::EntityNotFoundById, "No {$class} entity exists with the requested identifier.");
    }

    public static function bySpecification(string $class): self
    {
        return new self(OrmCode::EntityNotFoundBySpecification, "No {$class} entity matched the given specification.");
    }
}

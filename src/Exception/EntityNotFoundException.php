<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\NotFound;

// ── EntityNotFoundException ──────────────────────────────────────────

/**
 * Repository::get() found no entity (find() returns null instead, E-036).
 *
 * Family: Contract\Exception\NotFound (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class EntityNotFoundException extends \RuntimeException implements OrmException, NotFound
{
    /** The identifier is not echoed (E-047). */
    public static function byId(string $class, mixed $id): self
    {
        return new self("No {$class} entity exists with the requested identifier.", 5241);
    }

    public static function bySpecification(string $class): self
    {
        return new self("No {$class} entity matched the given specification.", 5242);
    }
}

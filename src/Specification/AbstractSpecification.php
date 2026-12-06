<?php

declare(strict_types=1);

namespace KaririCode\ORM\Specification;

use KaririCode\ORM\Contract\Specification;

// ── AbstractSpecification ────────────────────────────────────────────

/**
 * Base implementation providing boolean composition.
 *
 * Concrete specifications extend this and implement only isSatisfiedBy() and
 * toSqlFragment() — composition (and/or/not) is handled here (ADR-ORM-004 §3).
 */
abstract class AbstractSpecification implements Specification
{
    #[\Override]
    final public function and(Specification $other): Specification
    {
        return new AndSpecification($this, $other);
    }

    #[\Override]
    final public function or(Specification $other): Specification
    {
        return new OrSpecification($this, $other);
    }

    #[\Override]
    final public function not(): Specification
    {
        return new NotSpecification($this);
    }
}

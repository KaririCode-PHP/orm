<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Specification;

use KaririCode\ORM\Contract\Specification;

// ── AbstractSpecification ────────────────────────────────────────────

/**
 * Base class of specifications: and(), or() and not() build the composite
 * specifications, so a concrete one only implements isSatisfiedBy() and
 * toSqlFragment().
 *
 * Preconditions: the SQL and in-memory forms of a subclass agree;
 * placeholder names are unique across the specifications composed
 * together.
 *
 * Thread-safety: subclasses should be immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     final class Overdue extends AbstractSpecification
 *     {
 *         public function isSatisfiedBy(Entity $e): bool
 *         {
 *             return $e->dueAt < $this->today;
 *         }
 *
 *         public function toSqlFragment(): SqlFragment
 *         {
 *             return SqlFragment::of('due_at < :today', ['today' => $this->todayAsText]);
 *         }
 *     }
 *
 * References: ADR-004; SPEC-001 §7.3.
 *
 * @api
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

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
 * Preconditions: the SQL and in-memory forms of a subclass agree; a
 * placeholder name has one value across the specifications composed
 * together, or toSqlFragment() throws UnsafeQueryException (5332).
 *
 * Thread-safety: subclasses should be immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 * use KaririCode\ORM\Core\Specification\AbstractSpecification;
 *
 * final class Invoice implements EntityContract
 * {
 *     public function __construct(public int $cents = 0, public bool $paid = false) {}
 * }
 * final class Paid extends AbstractSpecification
 * {
 *     public function isSatisfiedBy(EntityContract $entity): bool { return $entity->paid; }
 *     public function toSqlFragment(): SqlFragment { return SqlFragment::of('paid = 1'); }
 * }
 * final class Large extends AbstractSpecification
 * {
 *     public function isSatisfiedBy(EntityContract $entity): bool { return $entity->cents > 10000; }
 *     public function toSqlFragment(): SqlFragment { return SqlFragment::of('cents > 10000'); }
 * }
 *
 * $toChase = (new Large())->and((new Paid())->not());
 *
 * assert($toChase->isSatisfiedBy(new Invoice(cents: 25000)));
 * assert(!$toChase->isSatisfiedBy(new Invoice(cents: 25000, paid: true)));
 * ```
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

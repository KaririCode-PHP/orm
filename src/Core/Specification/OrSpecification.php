<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── OrSpecification ──────────────────────────────────────────────────

/**
 * Disjunction of two specifications: `(left) OR (right)` in SQL, either
 * satisfied in memory.
 *
 * Preconditions: a placeholder name that both sides use has one value;
 * otherwise UnsafeQueryException (5332).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new Overdue($today))->or(new Flagged())`
 *
 * References: ADR-004; SPEC-001 §7.3.
 *
 * @internal
 */
final class OrSpecification extends AbstractSpecification
{
    public function __construct(
        private readonly Specification $left,
        private readonly Specification $right,
    ) {}

    #[\Override]
    public function isSatisfiedBy(Entity $entity): bool
    {
        return $this->left->isSatisfiedBy($entity)
            || $this->right->isSatisfiedBy($entity);
    }

    #[\Override]
    public function toSqlFragment(): SqlFragment
    {
        $leftFrag  = $this->left->toSqlFragment();
        $rightFrag = $this->right->toSqlFragment();

        // A specification without a condition is satisfied by every row, and so is the whole
        if ($leftFrag->isEmpty() || $rightFrag->isEmpty()) {
            return SqlFragment::empty();
        }

        return SqlFragment::of(
            "({$leftFrag->sql}) OR ({$rightFrag->sql})",
            SqlFragment::bindingsOf($leftFrag->bindings, $rightFrag->bindings),
        );
    }
}

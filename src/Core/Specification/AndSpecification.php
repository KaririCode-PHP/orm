<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── AndSpecification ─────────────────────────────────────────────────

/**
 * Conjunction of two specifications: `(left) AND (right)` in SQL, both
 * satisfied in memory.
 *
 * Preconditions: a placeholder name that both sides use has one value;
 * otherwise UnsafeQueryException (5332).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new Overdue($today))->and(new ForCustomer($id))`
 *
 * References: ADR-004; SPEC-001 §7.3.
 *
 * @internal
 */
final class AndSpecification extends AbstractSpecification
{
    public function __construct(
        private readonly Specification $left,
        private readonly Specification $right,
    ) {}

    #[\Override]
    public function isSatisfiedBy(Entity $entity): bool
    {
        return $this->left->isSatisfiedBy($entity)
            && $this->right->isSatisfiedBy($entity);
    }

    #[\Override]
    public function toSqlFragment(): SqlFragment
    {
        $leftFrag  = $this->left->toSqlFragment();
        $rightFrag = $this->right->toSqlFragment();

        if ($leftFrag->isEmpty()) {
            return $rightFrag;
        }
        if ($rightFrag->isEmpty()) {
            return $leftFrag;
        }

        return SqlFragment::of(
            "({$leftFrag->sql}) AND ({$rightFrag->sql})",
            SqlFragment::bindingsOf($leftFrag->bindings, $rightFrag->bindings),
        );
    }
}

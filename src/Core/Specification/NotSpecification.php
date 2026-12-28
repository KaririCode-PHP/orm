<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── NotSpecification ─────────────────────────────────────────────────

/**
 * Negation of a specification: `NOT (inner)` in SQL, the inverse in
 * memory.
 *
 * Preconditions: SQL NULL makes NOT (x = :v) false for rows where x is
 * NULL, while isSatisfiedBy() returns true for them; write the inner
 * specification to handle NULL when that matters. An inner specification
 * without a condition is satisfied by every row, so its negation selects none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new Overdue($today))->not()`
 *
 * References: ADR-004; SPEC-001 §7.3.
 *
 * @internal
 */
final class NotSpecification extends AbstractSpecification
{
    public function __construct(
        private readonly Specification $inner,
    ) {}

    #[\Override]
    public function isSatisfiedBy(Entity $entity): bool
    {
        return !$this->inner->isSatisfiedBy($entity);
    }

    #[\Override]
    public function toSqlFragment(): SqlFragment
    {
        $innerFrag = $this->inner->toSqlFragment();

        if ($innerFrag->isEmpty()) {
            return SqlFragment::of('1 = 0');
        }

        return SqlFragment::of(
            "NOT ({$innerFrag->sql})",
            $innerFrag->bindings,
        );
    }
}

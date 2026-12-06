<?php

declare(strict_types=1);

namespace KaririCode\ORM\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Query\SqlFragment;

// ── NotSpecification ─────────────────────────────────────────────────

/** SQL: NOT (inner) */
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
            return $innerFrag;
        }

        return SqlFragment::of(
            "NOT ({$innerFrag->sql})",
            $innerFrag->bindings,
        );
    }
}

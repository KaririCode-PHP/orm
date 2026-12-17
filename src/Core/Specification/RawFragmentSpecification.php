<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Query\SqlFragment;

// ── RawFragmentSpecification ─────────────────────────────────────────

/**
 * A SqlFragment wrapped as a specification, for SQL-only predicates:
 * AbstractRepository passes the tenant predicate and scope fragments this
 * way.
 *
 * isSatisfiedBy() always returns true: there is no in-memory form. A
 * fragment may start with its own AND or OR, which QueryBuilder keeps.
 *
 * Preconditions: the fragment's SQL is trusted and its values are bound.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $notArchived = new RawFragmentSpecification(SqlFragment::of('archived = false'));
 *     $builder     = $builder->withSpecification($notArchived);
 *
 * References: ADR-004, ADR-009.
 *
 * @api
 */
final class RawFragmentSpecification extends AbstractSpecification
{
    public function __construct(private readonly SqlFragment $fragment) {}

    /**
     * Not evaluable in-memory — this spec is infrastructure-only.
     * Returns true to avoid false negatives in mixed in-memory/DB pipelines.
     */
    #[\Override]
    public function isSatisfiedBy(Entity $entity): bool
    {
        return true;
    }

    #[\Override]
    public function toSqlFragment(): SqlFragment
    {
        return $this->fragment;
    }
}

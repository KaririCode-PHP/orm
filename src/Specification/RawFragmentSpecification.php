<?php

declare(strict_types=1);

namespace KaririCode\ORM\Specification;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Query\SqlFragment;

// ── RawFragmentSpecification ─────────────────────────────────────────

/**
 * Wraps a pre-built SqlFragment as a Specification.
 *
 * Used internally by AbstractRepository to inject infrastructure-level
 * SQL fragments (e.g. WHERE-based tenant isolation for MySQL) into the
 * QueryBuilder without exposing them as domain Specifications.
 *
 * isSatisfiedBy() always returns true — this specification is SQL-only;
 * in-memory evaluation is not supported for infrastructure predicates.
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

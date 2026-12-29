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
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Query\QueryBuilder;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 * use KaririCode\ORM\Core\Specification\RawFragmentSpecification;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $notArchived = new RawFragmentSpecification(SqlFragment::of('archived = false'));
 * $query = new QueryBuilder((new AttributeReader())->read(Order::class));
 *
 * assert(str_contains($query->withSpecification($notArchived)->build()->sql, 'archived = false'));
 * ```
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Core\Query\SqlFragment;

// ── Specification ────────────────────────────────────────────────────

/**
 * A business rule as an object: compiles to a SQL fragment for queries and
 * evaluates in memory against an entity, composable with and(), or() and
 * not().
 *
 * Repositories add toSqlFragment() to their WHERE clause; isSatisfiedBy()
 * answers the same rule for an object already loaded. Composition keeps
 * the bindings of both sides.
 *
 * Preconditions: the two forms agree; a placeholder name has one value
 * across composed specifications, so that a class used twice, with two
 * values, gives each a name of its own, as in the example.
 *
 * Thread-safety: implementations should be immutable; composition returns
 * new objects.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 * use KaririCode\ORM\Core\Specification\AbstractSpecification;
 *
 * final class MinimumTotal extends AbstractSpecification
 * {
 *     public function __construct(private readonly int $cents) {}
 *
 *     public function isSatisfiedBy(EntityContract $entity): bool
 *     {
 *         return $entity->total >= $this->cents;
 *     }
 *
 *     public function toSqlFragment(): SqlFragment
 *     {
 *         $name = "min_{$this->cents}";
 *         return SqlFragment::of("total >= :{$name}", [$name => $this->cents]);
 *     }
 * }
 *
 * $smallOrder = (new MinimumTotal(100_00))->not();
 * $order = new class implements EntityContract {
 *     public int $total = 45_00;
 * };
 *
 * assert($smallOrder->isSatisfiedBy($order));
 * assert($smallOrder->toSqlFragment()->sql === 'NOT (total >= :min_10000)');
 * ```
 *
 * References: ADR-004; SPEC-001 §7.3.
 *
 * @api
 */
interface Specification
{
    /**
     * In-memory evaluation — for domain validation without DB round-trip.
     */
    public function isSatisfiedBy(Entity $entity): bool;

    /**
     * Compiles the specification to a SQL fragment for the query engine.
     *
     * The returned fragment carries both the SQL string and its bound
     * parameters — never interpolated, always PDO-parameterized.
     */
    public function toSqlFragment(): SqlFragment;

    /**
     * Boolean AND composition.
     */
    public function and(Specification $other): Specification;

    /**
     * Boolean OR composition.
     */
    public function or(Specification $other): Specification;

    /**
     * Boolean NOT composition.
     */
    public function not(): Specification;
}

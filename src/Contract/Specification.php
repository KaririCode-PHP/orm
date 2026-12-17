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
 * Preconditions: the two forms agree; placeholder names in composed
 * specifications do not collide.
 *
 * Thread-safety: implementations should be immutable; composition returns
 * new objects.
 *
 * Side effects: none.
 *
 * Example: `$orders->findAll((new Overdue($today))->and(new ForCustomer($id))->not());`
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

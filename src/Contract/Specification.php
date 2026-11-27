<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

use KaririCode\ORM\Query\SqlFragment;

// ── Specification ────────────────────────────────────────────────────

/**
 * Type-safe composable query criteria — Specification Pattern.
 *
 * Specifications encapsulate a single business rule as a reusable, testable
 * object. They compile to a SqlFragment for execution, but can also be
 * evaluated in-memory against an entity (isSatisfiedBy).
 *
 * Composition follows boolean algebra:
 *
 *   $spec = new ActiveTenant()
 *       ->and(new WithinQuota($limit))
 *       ->or(new PremiumTier());
 *
 * (ADR-ORM-004 — Specification Pattern)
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

# ADR-004: Specification Pattern for Queries

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Repository methods like `findByStatusAndTenantAndDateRange(...)` proliferate combinatorially. Each new filter requires a new method or an explosion of optional parameters.

## Decision

Adopt the Specification pattern (Evans, DDD, Ch. 9) with dual evaluation:

1. **SQL compilation** via `toSqlFragment()` — for database queries.
2. **In-memory evaluation** via `isSatisfiedBy(Entity)` — for domain validation without DB round-trip.

Specifications compose via boolean algebra: `and()`, `or()`, `not()`. The `AbstractSpecification` base class provides composition; concrete specifications implement only `isSatisfiedBy()` and `toSqlFragment()`.

All SQL fragments use PDO-parameterized bindings — never interpolated values. Parameter names are auto-suffixed with counters to prevent collisions in composed specifications.

## Amendment — 8.4.0 (2027-01-01): the SQL of a composition selects what `isSatisfiedBy()` accepts

A specification may have an empty fragment: no filter was chosen, so every row satisfies it. `and()` and `not()` followed that since 8.3.0. `or()` dropped the empty side and selected only the rows of the other one, while `isSatisfiedBy()` of the same object accepted every entity. `or()` with an empty side is empty now. A list that relied on the old result shows more rows after the upgrade: if an unfilled filter must not open the list, leave it out of the `or()`.

## Alternatives Considered

- **Criteria API (Doctrine style):** Less type-safe, harder to test in isolation. Rejected.
- **Query builder only:** No in-memory evaluation capability. Rejected.
- **Scope closures (Laravel style):** Not composable, not independently testable. Rejected.

## Consequences

- Each business rule is a reusable, testable class.
- `$repo->findAll(new ActiveTenant()->and(new WithinQuota($limit)))` reads naturally.
- `RawFragmentSpecification` bridges infrastructure predicates (tenant isolation) into the same composition model.
- The QueryBuilder parenthesizes every condition body when assembling the WHERE clause, so a top-level `OR` inside a composed specification cannot break out of the surrounding AND-chain (which would otherwise leak soft-deleted or cross-tenant rows through SQL operator precedence).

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

## Alternatives Considered

- **Criteria API (Doctrine style):** Less type-safe, harder to test in isolation. Rejected.
- **Query builder only:** No in-memory evaluation capability. Rejected.
- **Scope closures (Laravel style):** Not composable, not independently testable. Rejected.

## Consequences

- Each business rule is a reusable, testable class.
- `$repo->findAll(new ActiveTenant()->and(new WithinQuota($limit)))` reads naturally.
- `RawFragmentSpecification` bridges infrastructure predicates (tenant isolation) into the same composition model.
- The QueryBuilder parenthesizes every condition body when assembling the WHERE clause, so a top-level `OR` inside a composed specification cannot break out of the surrounding AND-chain (which would otherwise leak soft-deleted or cross-tenant rows through SQL operator precedence).

# ADR-012: CQRS Read-Model Projections

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

List endpoints, dashboards, and search results need denormalized data that spans multiple entities. Hydrating full entity graphs via the UoW is expensive (Reflection, snapshot creation, identity-map tracking) and wastes resources when the data is read-only.

Doctrine 3 removed partial objects, leaving a gap for lightweight projections.

## Decision

Introduce `ReadModel` marker interface, `ReadModelHydrator` (constructor injection, no Reflection), and `ReadModelQuery` (fluent SQL builder with cursor pagination and result caching).

Key properties:
- ReadModels are **never tracked** by UnitOfWork — zero change-detection overhead.
- ReadModels are **never stored** in IdentityMap — always fresh from the DB.
- ReadModels are hydrated via **constructor promotion** — type-safe, no `setValue()`.

`ReadModelQuery` supports arbitrary SQL (JOINs, aggregates, subqueries), result caching via `QueryCache` with SHA-256 cache keys, and cursor pagination via the same `CursorPage` used by entity repositories.

## Amendment — 8.4.0 (2027-01-01): `count()` counts what `get()` reads

`count()` replaced the select by `COUNT(*)`. With `groupBy()` the database then answers one number for each group, and the first was returned as the total; a page of a report with 300 groups said that it had as many rows as its first group. `having()` with an alias of the select failed. A query with `groupBy()`, `having()` or a DISTINCT select is counted as a whole, as the subquery of a `COUNT(*)`. The others keep the plain `COUNT(*)`, which needs no subquery.

## Amendment — 8.4.0 (2027-01-01): each condition has its own parentheses

The conditions of `where()` and `orWhere()` were joined as they were written. An `OR` inside one left the `AND` chain, so a condition on the tenant no longer held for the second branch. Each has its parentheses now, as in the query builder of the repositories ([ADR-004](ADR-004-specification-pattern.md)).

## Alternatives Considered

- **DTOs hydrated from entity arrays:** Requires full entity hydration first — defeats the purpose. Rejected.
- **Raw array results:** No type safety, no IDE support. Rejected.
- **Separate read database (full CQRS):** Correct for large scale but overkill for single-DB deployments. The ORM provides the projection layer; external event-driven sync is optional.

## Consequences

- 3–5× faster than full entity hydration for list endpoints.
- `ReadModelQuery::withCache()` eliminates repeated DB hits for sidebar/header projections.
- Since 8.3.0 `withCache()` neither reads nor fills the cache inside a transaction. The key holds the SQL and its bindings, not the tenant that row-level security reads there, and the rows can be uncommitted. A query that is cached outside a transaction names the tenant in its conditions, when its rows depend on it.
- Same cursor pagination API as entity repositories — consistent consumer experience.
- No UoW, no IdentityMap — ReadModels are stateless projections.

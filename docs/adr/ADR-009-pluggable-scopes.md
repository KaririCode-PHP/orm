# ADR-009: Pluggable Global Query Scopes

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Soft-delete filtering and tenant WHERE injection were hardcoded in `AbstractRepository`. Adding new cross-cutting query predicates (e.g., "active only", "not archived", "within date range") required modifying the repository base class.

## Decision

Introduce `QueryScope` contract and `ScopeRegistry`. Scopes are registered at bootstrap and applied automatically to every query for applicable entity classes.

```php
interface QueryScope
{
    public function appliesTo(string $entityClass): bool;
    public function apply(string $entityClass): ?SqlFragment;
}
```

`AbstractRepository::buildQuery()` collects applicable scopes from the registry and appends their SQL fragments. Scopes can be suppressed per-query via `withoutScope()` which returns an immutable clone.

## Alternatives Considered

- **Aspect-oriented query modification:** Too implicit, hard to debug. Rejected.
- **Repository decorator chain:** One decorator per scope — correct but verbose. Rejected as default mechanism.

## Consequences

- New cross-cutting predicates require zero changes to `AbstractRepository`.
- `withoutScope()` returns an immutable clone — the shared registry is never mutated at runtime.
- SoftDeleteScope is now just another pluggable scope, not special-cased infrastructure.

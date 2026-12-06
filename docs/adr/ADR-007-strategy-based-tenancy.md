# ADR-007: Strategy-Based Multi-Tenancy

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Multi-tenancy has three common implementations: schema-per-tenant, database-per-tenant, and shared-table with row-level filtering. Each database engine offers different primitives (PostgreSQL RLS, MySQL WHERE injection, SQLite single-tenant).

## Decision

Abstract tenant isolation behind `TenantStrategy` (Strategy pattern):

- **PostgreSqlTenantStrategy:** `set_config('app.current_tenant', :id, true)` inside a transaction + RLS policies. Server-side enforcement — no WHERE injection needed.
- **MySqlTenantStrategy:** `tenantWhereFragment()` returns a parameterized `SqlFragment` (`tenant_id = :__tenant_id`) injected by `AbstractRepository`. Application-level enforcement. The tenant id is always bound, never interpolated: escaping by doubling quotes is not safe on MySQL with backslash escapes enabled (default `sql_mode`).
- **NullTenantStrategy:** No-op for single-tenant apps and testing.

The `TenantConnectionFactory` wraps the Connection and activates the tenant context before every query. `withTenantTransaction()` handles TX lifecycle + tenant activation atomically.

## Alternatives Considered

- **Schema-per-tenant:** Strong isolation but migration complexity grows linearly with tenants. Deferred to future version.
- **Hardcoded PostgreSQL-only:** Limits framework portability. Rejected.

## Consequences

- The connection re-activates the tenant at the start of every outermost transaction (UnitOfWork flushes included) and `resetForRequest()` clears it. Verified on PostgreSQL 16 with a non-owner role and `FORCE ROW LEVEL SECURITY`; before 4.6.1, RLS writes were rejected.

- Same application code runs on PostgreSQL (RLS) and MySQL (WHERE) without modification.
- PostgreSQL: zero WHERE injection — RLS policies enforce isolation transparently.
- MySQL: every repository read of a tenant-scoped entity (`#[Entity(rlsEnabled: true)]`, the flag that also enables RLS on PostgreSQL) carries `WHERE tenant_id = :__tenant_id`, `find()` by id included; global entities carry none. Raw SQL (`AbstractRepository::query()`, read models, relation loading) adds its own predicate. Before the fix of 2026-12-06, `find()` carried none and global tables failed while a tenant was active.
- `TenantContext` is per-request; in Swoole/RoadRunner it must be fiber-scoped.
- Since 4.7.0 the current tenant lives in a `Contract\Context\ContextStorage` slot (`TenantScope`), so fibers and coroutines never share it (Spec V4.3.3 §12; ADR-015).

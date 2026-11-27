# ADR-013: DatabaseConnection Contract

**Status:** Accepted
**Date:** 2026-09-29
**Authors:** Walmir Silva

## Context

Nineteen services type-hinted the concrete `final class Connection`, including the `Contract\Connection\TenantStrategy` interface itself — a contract depending on a concrete class. PHPUnit cannot create test doubles of final classes, so 27 tests errored and the suite had never passed. `execute()` also leaked `\PDOStatement` through every caller.

## Decision

Introduce `Contract\DatabaseConnection`, implemented by `Connection\Connection`. All services, the `TenantStrategy` contract and `Migration` depend on it. `execute()` returns `int` (affected rows), mirroring Doctrine DBAL's `executeStatement()`. `driverName()` is part of the contract so defaults (tenant strategy, dialect) follow the actual driver instead of assuming PostgreSQL.

The interface is named `DatabaseConnection` because `Contract\Connection\` is already a namespace (TenantStrategy) and the concrete class keeps the short name `Connection` for bootstrap code.

## Alternatives Considered

- **Remove `final` from Connection:** makes internals extensible by accident. Rejected.
- **Bypass-finals test tooling:** hides the design problem instead of fixing it. Rejected.
- **Real SQLite everywhere:** adopted for integration tests, but unit tests still need a seam (SchemaManager introspection is PostgreSQL/MySQL specific).

## Consequences

- Contracts no longer depend on concrete classes; services are testable with plain mocks.
- BREAKING: custom `TenantStrategy` and `Migration` implementations must type-hint `DatabaseConnection`; callers of `execute()` receive `int`.
- `Connection` stays `final`.

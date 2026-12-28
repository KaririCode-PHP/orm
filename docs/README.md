# KaririCode\ORM — Documentation

The index of the specification, the guide, the decision records and the
quality records of kariricode/orm. The [README](../README.md) says what the
library is for.

## Guides

| Guide | For |
|-------|-----|
| [Persistence review and upgrade guide](ORM-REVIEW.md) | Workers and tenants, writes and concurrency, the outbox relay, schema and telemetry |
| [Benchmarks](../benchmarks/README.md) | Comparing with PDO and Doctrine on your machine |
| [Performance studies](performance-studies/README.md) | What was measured, on which revision, and what was decided |

## Architecture Decision Records

| ADR | Title | Status |
|-----|-------|--------|
| [ADR-001](adr/ADR-001-attribute-only-mapping.md) | Attribute-Only Mapping | Accepted |
| [ADR-002](adr/ADR-002-transactional-outbox.md) | Transactional Outbox for Domain Events | Accepted |
| [ADR-003](adr/ADR-003-repository-first-api.md) | Repository-First Public API | Accepted |
| [ADR-004](adr/ADR-004-specification-pattern.md) | Specification Pattern for Queries | Accepted |
| [ADR-005](adr/ADR-005-readonly-hydration.md) | Readonly Hydration via Reflection | Accepted |
| [ADR-006](adr/ADR-006-advisory-lock-concurrency.md) | Advisory Lock Concurrency | Accepted |
| [ADR-007](adr/ADR-007-strategy-based-tenancy.md) | Strategy-Based Multi-Tenancy | Accepted |
| [ADR-008](adr/ADR-008-cursor-pagination.md) | Cursor-Based Pagination | Accepted |
| [ADR-009](adr/ADR-009-pluggable-scopes.md) | Pluggable Global Query Scopes | Accepted |
| [ADR-010](adr/ADR-010-soft-delete-semantics.md) | Soft-Delete with Cascade and Restore | Accepted |
| [ADR-011](adr/ADR-011-optimistic-locking.md) | Optimistic Locking via Version Counter | Accepted |
| [ADR-012](adr/ADR-012-cqrs-read-models.md) | CQRS Read-Model Projections | Accepted |
| [ADR-013](adr/ADR-013-database-connection-contract.md) | DatabaseConnection Contract | Accepted |
| [ADR-014](adr/ADR-014-post-flush-state.md) | Post-Flush State and Dirty-Only Behaviors | Accepted |
| [ADR-015](adr/ADR-015-contract-2.11-alignment.md) | Alignment with kariricode/contract 2.11 and Spec V4.3.3 | Accepted |
| [ADR-016](adr/ADR-016-spec-naming.md) | Names and accessors follow Spec V4.3.3 §16 and §18 | Accepted |
| [ADR-017](adr/ADR-017-toolchain-through-kcode.md) | Gates through KaririCode Devkit, with the root configs | Accepted |
| [ADR-018](adr/ADR-018-mapping-options-applied.md) | Every mapping option is applied (Q20) | Accepted |
| [ADR-019](adr/ADR-019-exceptions-on-kariricode-exception.md) | Exceptions on kariricode/exception | Accepted |
| [ADR-020](adr/ADR-020-ports-provider-and-the-dbal.md) | PSR ports, a service provider, and the boundary with kariricode/database | Accepted |
| [ADR-021](adr/ADR-021-optimistic-lock-is-a-conflict.md) | An optimistic-lock failure is a Conflict | Accepted |
| [ADR-022](adr/ADR-022-specification-4-8-1-one-class-per-failure.md) | Specification 4.8.1: one class per failure, typed failure data, names of the domain, a hydration lane | Accepted |
| [ADR-023](adr/ADR-023-migration-commands-and-recipe.md) | Migration commands for kariricode/console and a recipe for kcli add | Accepted |
| [ADR-024](adr/ADR-024-isolation-refusals-name-their-rule.md) | Isolation refusals name their rule, and the scope of a repository holds | Accepted |
| [ADR-025](adr/ADR-025-unconfirmed-results-quarantine-the-connection.md) | An unconfirmed result quarantines the connection, and events wait for the outermost commit | Accepted |
| [ADR-026](adr/ADR-026-a-transaction-that-the-database-gave-up.md) | A transaction that the database gave up takes no more statements | Accepted |
| [ADR-027](adr/ADR-027-libpq-says-whether-a-connection-was-lost.md) | libpq says whether a PostgreSQL connection was lost | Accepted |

## Specifications

| SPEC | Title |
|------|-------|
| [SPEC-001](spec/SPEC-001-orm.md) | ORM Component Specification |

## Error Code Allocation

Range **5200–5399** (ecosystem registry). Full map: SPEC-001 §13. Compliance record: [QD-V4110-COMPLIANCE](quality/QD-V4110-COMPLIANCE.md); earlier ones: [QD-V480-COMPLIANCE](quality/QD-V480-COMPLIANCE.md), [QD-V460-COMPLIANCE](quality/QD-V460-COMPLIANCE.md), [QD-V433-COMPLIANCE](quality/QD-V433-COMPLIANCE.md); the import's gap analysis: [QD-V433-GAP-ANALYSIS](quality/QD-V433-GAP-ANALYSIS.md); the move to ASVS level 2: [QD-V4103-ORM-L2-CANDIDATE](quality/QD-V4103-ORM-L2-CANDIDATE.md).

## ARFA 1.3 Conformance

**Level:** 1 (Structural)

| Principle | Application |
|-----------|-------------|
| P1 — Immutable State | Entities are readonly POPOs; ClassMetadata, ChangeSet, SqlFragment are immutable |
| P2 — Reactive Flow | UoW flush pipeline: Behaviors → Callbacks → SQL → Outbox → Commit |
| P4 — Protocol Agnostic | Dialect abstraction (PostgreSQL, MySQL, SQLite); clock, log and cache through the PSR-20, PSR-3 and PSR-16 interfaces (ADR-020) |
| P5 — Observability | QueryLogger contract, InMemoryQueryLogger for N+1 detection |

`tests/Conformance` checks the rules on every build (SPEC-001 §17).

## References

- Fowler, M. "Patterns of Enterprise Application Architecture" — Unit of Work, Identity Map, Repository
- Evans, E. "Domain-Driven Design" — Aggregate Root, Specification Pattern, Value Object
- Cwalina, K. & Abrams, B. "Framework Design Guidelines" — Exception design, naming
- Martin, R. "Clean Code" — Naming conventions, comment philosophy

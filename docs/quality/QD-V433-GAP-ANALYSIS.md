# QD-V433: ORM 4.8.0 — gap analysis against Spec V4.3.3

**Status:** Measured · **Date:** 2026-10-04 · PHP 8.4.23, PHPUnit 11.5, PHPStan 2

The gate rows below (PHPStan max, Psalm, complexity, mutation, supply chain, LICENSE/CONTRIBUTING/SECURITY) are superseded by [QD-V433-COMPLIANCE](QD-V433-COMPLIANCE.md) (2026-12-06); the other open rows still stand.

## Closed in 4.7.0

| Rule | Before | After |
|---|---|---|
| Contract exception families (§8.4) | none | 17 exceptions, one family each (conformance test) |
| Error-code range (registry) | 9000–9499, colliding | 5200–5399 |
| Inheritance ≤ 2 | 13 exceptions at depth 3 | 0 |
| `throw new` outside factories | 12 | 0 |
| Messages echo input (E-047) | ids, values, cursors, tenant ids | removed |
| Serialization on domain types (E-001) | `DomainEvent::jsonSerialize()` | `SerializableData` + properties |
| Reconstitution (§9.2, E-041) | `setValue()` ×4, no virtual check | `setRawValue()`, virtual skipped, reflection cached |
| `find`/`get` split (§9.3, E-036) | `findOrFail()` | `get()` throws `NotFound` |
| Context state (§12) | mutable `TenantContext` field | `ContextStorage` slot |
| Composer metadata (§4) | `extra.arfa` | `extra.kariricode` |
| Section markers | 77/78 columns | 72 |
| Code style PER-CS 2.0 — import, 2026-11-27 | 27 files | 0 (ADR-017) |
| No `*Manager` names (§16) — 4.8.0 | 3 | 0 (`Session`, `SchemaComparator`; ADR-016) |
| No zero-argument `getX()` (§18) — 4.8.0 | 3 | 0 (properties `$unitOfWork`, `$tenantContext`) |

## Open (measured, not yet addressed)

| Rule | Measured | Note |
|---|---|---|
| Parameters ≤ 4 (§13) | 19 methods | `ClassMetadata` constructor has 19 → Parameter Objects |
| Public methods ≤ 10 (soft) | 7 types | document or split |
| Docblocks C1–C5 (§17) | 0 types with Preconditions / Thread-safety / Side effects / @since | 136 types |
| PHPStan level max (§29.1) | 268 errors | level 5 is clean |
| Psalm errorLevel 1, complexity budgets, Infection MSI ≥ 80 % | not run | gates of §29.1; the toolchain is in place (ADR-017) |
| Supply chain (§32) | lock committed and CI added (ADR-017, 2026-11-27); no SBOM yet | |
| LICENSE, CONTRIBUTING, SECURITY | missing | |
| PSR ports for cache/log/events/clock (contract ADR) | own `QueryCache`, `QueryLogger`, `DomainEventPublisher`; `new DateTimeImmutable()` in behaviors | PSR-16/3/14/20 adapters |
| `DI\ServiceProvider` | none | provider that wires the stack |
| Overlap with `kariricode/database` (6000–6199) | Connection, dialects, schema and migrations live in both | needs an ADR |

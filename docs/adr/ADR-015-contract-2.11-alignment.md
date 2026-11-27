# ADR-015: Alignment with kariricode/contract 2.11 and Spec V4.3.3

**Status:** Accepted
**Date:** 2026-10-04
**Authors:** Walmir Silva

## Context

Ecosystem decisions made after 4.6.1 apply to the ORM:

- `kariricode/contract` 2.11.0 ships the exception families of Spec §8.4 (`Validation`, `NotFound`, `Configuration`, `Protocol`, `ContainerFailure`, `Runtime`), `Context\ContextStorage` (§12), `SerializableData` (§9.1), `DI\ServiceProvider` and the `Resilience` ports. Its migration table moves the tenancy `TenantContext` into `ContextStorage`.
- The ecosystem registry reserves **5200–5399** for the ORM (Database SPEC §11). The 4.x codes 9000–9499 overlapped Console, I18n, Tenancy and CLI.
- Spec §9.2 (E-041) requires the ORM hydrator to write with `ReflectionProperty::setRawValue()` and to skip virtual properties; §9.3 (E-036) splits `find()` (nullable) from `get()` (throws `NotFound`).
- Composer metadata moved from `extra.arfa` to `extra.kariricode` (Spec §4, E-044).

## Decision

1. `OrmException` becomes a marker interface extending `Contract\Exception\ExceptionInterface`; every concrete exception extends `\RuntimeException` (depth 2) and implements exactly one family. Client-supplied cursors fail with `InvalidCursorException` (`Protocol`, HTTP 400); builder misuse with `QueryDefinitionException` (`Validation`). Ad-hoc `throw new` sites became named factories.
2. Codes move to 5200–5399 (table in the CHANGELOG); retired codes are never reused.
3. `DomainEvent` extends `SerializableData` and exposes `eventId`, `eventType`, `occurredAt` as `{ get; }` properties; the outbox calls `json_encode($event)`.
4. `Repository::get()` added; `findOrFail()` is a deprecated alias.
5. `TenantContext` stores a `TenantScope` in a `ContextStorage` (default `InMemoryContextStorage`; long-running runtimes inject theirs).
6. `Connection` takes `Contract\Resilience\RetryPolicy`; the ORM ships `TransientFailureRetryPolicy`.
7. The hydrator follows §9.2 exactly (raw reads/writes, virtual properties skipped, reflection cached).
8. Tooling follows the Spec, not the Devkit, where they differ (`devkit.php` removed).

## Alternatives Considered

- **`ErrorKind` enum on each exception** (DataFlow 5.0, written when 2.11 was not available): avoids the dependency but duplicates the families the contract now defines. Rejected.
- **Keep 9000–9499 and let others move:** the registry allocated those blocks first. Rejected.
- **PSR-11-style tenant resolver instead of ContextStorage:** the contract decided tenancy lives in `ContextStorage`. Rejected.

## Consequences

- Breaking for callers that catch `OrmException` as a class, implement `DomainEvent`, `TenantStrategy` or `Repository`, construct `RetryPolicy`, or assert old codes. Per the ecosystem versioning rule (major = spec generation; breaking changes before the first installable release are a minor bump with a CHANGELOG note) this is **4.7.0**.
- Until `kariricode/contract` 2.11.0 is tagged, installation needs a path repository (README).
- Verified by `tests/Conformance/ExceptionConformanceTest` and `tests/Regression/ReconstitutionTest`.

## References

- KaririCode Spec V4.3.3 §4, §8.4, §9.1–§9.3, §12; errata E-001, E-036, E-041, E-044, E-047.
- kariricode/contract 2.11.0 ADR (cross-cutting contracts) and its §8.5 migration table.
- Fowler, M. *Patterns of Enterprise Application Architecture* — Data Mapper.
- PHP RFC: Property Hooks (PHP 8.4) — `ReflectionProperty::setRawValue()`, `isVirtual()`.

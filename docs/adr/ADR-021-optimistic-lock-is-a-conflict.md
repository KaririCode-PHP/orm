# ADR-021: An optimistic-lock failure is a Conflict

**Status:** Accepted
**Date:** 2026-12-12
**Authors:** Walmir Silva

## Context

[KaririCode Specification ADR-001](https://github.com/KaririCode-PHP/specification/blob/main/adr/ADR-001-protocol-agnostic-error-model.md)
classifies a failure once and lets each protocol encode it. Its matrix has
a Conflict category for an optimistic lock: HTTP 409, gRPC ABORTED, CLI 75,
and a queue that retries with backoff. kariricode/contract 2.14 adds the
`Conflict` family under `Runtime`, and kariricode/exception 2.1 its base,
`ConflictException`.

`OptimisticLockException` (ADR-011) extended the Runtime base. An edge read
it as a Runtime failure: HTTP 503 with Retry-After, gRPC UNAVAILABLE. Both
say "the service is unavailable, call again", while the right answer is
"the resource changed after you read it: read it again". The Specification
ADR names this in its consequences: the ORM throws where Spec §8.1 lists a
conflict as a Result, both paths are accepted for now, and the ORM
correction is separate.

## Decision

- `OptimisticLockException` extends `ConflictException` of
  kariricode/exception. It implements `Conflict`, which extends `Runtime`,
  so every `catch (Runtime)` still catches it.
- Its code (5235, `VersionMismatch`), message and factory do not change.
- The exception conformance test accepts the base of a Runtime subfamily
  for an exception of that subfamily.
- kariricode/exception `^2.1`.

## Sources

- KaririCode Specification ADR-001, the Conflict row of the matrix and its
  consequences.
- kariricode/contract ADR-011 (the families of 2.14); kariricode/exception
  ADR-005 (`Category`).
- ADR-011 (optimistic locking), ADR-019 (exceptions on kariricode/exception).

## Consequences

- An HTTP edge answers 409 with the generic text of a conflict; a gRPC edge
  ABORTED, which gRPC reads as "retry at a higher level"; a queue retries the
  job with backoff, which reloads the entity.
- A Result for a conflict (Spec §8.1) stays possible; this ADR only fixes the
  category of the exception path.
- `instanceof` the abstract base `KaririCode\Exception\RuntimeException` is
  now false for it. That base is a parent for implementations, not a family
  to catch: kariricode/exception has callers catch families, and `Runtime`,
  `OrmException` and SPL's `\RuntimeException` still match. The two bases
  declare the same members, so no method, property or signature of the
  exception changes (Spec §32.3), and the change ships in a minor release; a
  caller that catches the base catches `Runtime` instead.

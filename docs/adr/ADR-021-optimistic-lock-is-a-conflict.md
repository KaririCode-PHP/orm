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

- `OptimisticLockException` implements `Conflict` of kariricode/contract
  2.14, a subfamily of `Runtime`, and keeps the Runtime base of
  kariricode/exception. `Category::of()` reads Conflict before Runtime, so an
  edge encodes it as a conflict, and every catch of `Runtime` or of that base
  still catches it: the release adds a family and removes nothing.
- 6.0.0 moves it to `ConflictException`, the base of the family, as the
  exception conformance test then requires of every exception.
- Its code (5235, `VersionMismatch`), message and factory do not change.
- kariricode/contract `^2.14.1`, which declares `Conflict`.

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
- Until 6.0.0 the exception carries two classifications, its Runtime base
  and its Conflict family; only the family decides how an edge answers. The
  same transition is used by kariricode/tenancy for an inactive tenant.

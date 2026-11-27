# ADR-011: Optimistic Locking via Version Counter

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Long-running business operations (e.g., user edits a form for 5 minutes) cannot hold database locks. Pessimistic locking wastes resources on read-heavy workloads. The ORM needs a mechanism to detect concurrent modifications at write time.

## Decision

Properties annotated with `#[Version]` carry an integer version counter. The UoW appends `WHERE version = :expected` to UPDATE statements and increments the column in the same SET clause. If 0 rows are affected, a concurrent modification occurred and `OptimisticLockException` is thrown.

On INSERT, the version is initialized to 0. After each successful UPDATE, the in-memory version is bumped to keep snapshots consistent.

## Alternatives Considered

- **Pessimistic locking (SELECT FOR UPDATE):** Holds locks during user think-time. Rejected for typical web workloads.
- **Timestamp-based versioning:** Clock skew across replicas makes sub-millisecond comparison unreliable. Rejected.
- **Hash-based change detection:** Requires hashing all columns — more expensive than a single integer compare. Rejected.

## Consequences

- Zero contention on reads — no locks acquired.
- Concurrent writes are detected at flush time with a clear exception and recovery path.
- Version column adds 4 bytes per row — negligible overhead.
- Callers must catch `OptimisticLockException` and retry with a fresh entity.

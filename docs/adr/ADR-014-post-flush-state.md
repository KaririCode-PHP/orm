# ADR-014: Post-Flush State and Dirty-Only Behaviors

**Status:** Accepted
**Date:** 2026-09-29
**Authors:** Walmir Silva

## Context

`UnitOfWork::flush()` called `reset()` after every flush — including the no-change fast path — clearing managed entities and snapshots. Loaded entities were silently detached: a second modification followed by `flush()` was never written, while the IdentityMap kept returning the detached instance. Behaviors (Timestampable, Blameable) also ran on every managed entity, so one dirty entity made all others dirty (write amplification, wrong audit timestamps, spurious version bumps).

## Decision

1. The dirty set is computed before behaviors run; behaviors, `preUpdate`/`postUpdate` callbacks and UPDATEs apply only to it.
2. After COMMIT, `commitState()` keeps inserted, updated and restored entities MANAGED with a fresh snapshot of the persisted state; removed and force-deleted entities stop being tracked. Entities scheduled during the flush stay queued.
3. After a failed flush, the UoW and the IdentityMap are cleared (the equivalent of Doctrine closing its EntityManager): in-memory instances may carry rejected changes and must be reloaded.

## Alternatives Considered

- **Keep reset() and ask callers to re-persist:** silent data loss by default. Rejected.
- **Keep state after failure:** entities may hold bumped versions and rolled-back identities; a retry would fail or corrupt data. Rejected.

## Consequences

- Consecutive flushes persist every change (Doctrine semantics).
- A flush with no changes writes nothing and keeps tracking intact.
- After a failed flush, callers must reload entities before retrying.
- Pinned by `tests/Integration/EndToEnd/PersistenceLifecycleTest`, verified by mutation (reintroducing each bug fails its test).

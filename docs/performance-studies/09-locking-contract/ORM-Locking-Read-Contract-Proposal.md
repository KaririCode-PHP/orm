# Proposed Contract: Managed Lookup with Locking in KaririCode ORM

**Status:** Proposal validated on a flat fixture; not a published API.
**Reproduced baseline:** `211757d53c46e80e7b63d789fbbc364fd7dee0ec` with only the hydrator from `4be4f47eaa509ec96a6970062548255f76c875cc`, matching the A/B experiment.
**Decision:** Retain the experimental implementation without changing the default or the main branch.

## 1. Why a New API Must Define In-Memory State

The ORM already provides [`AbstractRepository::lock()`](https://github.com/KaririCode-PHP/orm/blob/211757d53c46e80e7b63d789fbbc364fd7dee0ec/src/Core/Repository/AbstractRepository.php#L151-L168). It acquires a lock and returns a boolean; **the contract neither returns an entity nor promises to refresh one**. A regular lookup, by contrast, can reuse the Identity Map instance. Combining the two with the standard private hydrator returned the old instance in the prototype: the locking SELECT saw an inventory quantity of 99; the object held 100. This blocks the new API; it does not retroactively make `lock()` defective.

The proposal is an explicit locking-lookup capability for repositories that support it. Do not add a method to an existing interface before checking compatibility with external implementations. Do not change the meaning of `find()` or `lock()`.

## 2. Proposed Contract

| State | Required outcome |
|---|---|
| No active transaction | Reject before issuing a query. Never open and close an internal transaction that releases the lock before returning the entity. |
| Database does not support row-level locking | Explicitly reject this API operation. On SQLite, applications that need serialized writes require a different strategy and contract; normal reads remain available. |
| Row missing, invisible to the tenant, or soft-deleted and excluded by scope | Return no result under the lookup contract; do not retrieve an unlocked entity from cache. If `SKIP LOCKED` is eventually exposed, it must be an explicit option. |
| Entity absent from the Identity Map | Issue one dialect-specific query with scope and locking; hydrate normally and preserve the concrete class, tracking, snapshot, and lifecycle. |
| Clean managed instance and a newer row | Preserve object identity. Apply new values to updatable fields and align the snapshot **within the same state transition**. If the update cannot be performed completely (changed readonly field, different discriminator, or undefined relationship/embedded-object semantics), reject without partial modification rather than creating a copy. Do not inadvertently trigger a second `postLoad` sequence. |
| Instance has local edits, relationship changes, or a scheduled operation | Explicitly reject this case in the initial contract. Do not overwrite changes, flush implicitly, or return the instance as though it reflected the locked row. Any change-merging policy must be a separate, explicit service. |
| Savepoint rollback, outer rollback, or unknown outcome | Do not continue serving the updated state as managed for a discarded transaction. Preserve quarantine guarantees. Define invalidation scoped to the affected boundary rather than adopting an unreviewed global reset that discards unrelated work. |

Reuse the existing lookup's filters, names and bindings, tenancy strategy, and transaction boundary. The integrated path must honor [ADR-007](https://github.com/KaririCode-PHP/orm/blob/211757d53c46e80e7b63d789fbbc364fd7dee0ec/docs/adr/ADR-007-strategy-based-tenancy.md), [ADR-014](https://github.com/KaririCode-PHP/orm/blob/211757d53c46e80e7b63d789fbbc364fd7dee0ec/docs/adr/ADR-014-post-flush-state.md), [ADR-025](https://github.com/KaririCode-PHP/orm/blob/211757d53c46e80e7b63d789fbbc364fd7dee0ec/docs/adr/ADR-025-unconfirmed-results-quarantine-the-connection.md), and [SPEC-001](https://github.com/KaririCode-PHP/orm/blob/211757d53c46e80e7b63d789fbbc364fd7dee0ec/docs/spec/SPEC-001-orm.md). Do not bypass the existing UoW state-management strategy.

## 3. Executed Validation

| Engine | Result |
|---|---|
| PostgreSQL 17.12 | **7/7**, including scope enforced by server-side RLS |
| MySQL 8.4.13 | **7/7**, with tenant predicates in the lab |
| MariaDB 10.11.19 | **7/7**, with tenant predicates in the lab |
| SQLite 3.46.1 | **2/2**, covering rejection without a transaction and explicit rejection of row-level locking |

On each of the three servers, the proof checked the transaction requirement; a cold managed lookup; the 100 → 99 update on the **same instance** without marking it dirty or issuing an unintended update; rejection of a local edit without erasing it; missing rows and tenant scoping; outer rollback after savepoint release; and partial savepoint rollback. The runs used PHP 8.4.28 and real disposable databases. Scripts and results are included in the package. All four runs returned exit code 0.

The proof uses a flat inventory entity with one mutable property and a dedicated session. Reflection is limited to the fixture and is not proposed for integration. The rollback callback clears the dedicated test session; it **does not** demonstrate selective invalidation that preserves changes to other objects. The proof does not cover composite primary keys, ghosts, changed readonly columns, custom conversion functions, relationships or embedded objects, polymorphic classes, additional scopes, scheduled removal, indeterminate commit, pooling, or native MySQL/MariaDB tenancy policies. The full DevKit suite was not run, and the performance benchmark was not repeated with this new contract.

## 4. Promotion Gate

1. Codify the contract in the repository's ADR/SPEC and API tests without introducing a backward-incompatible extension to the existing interface.
2. Cover the untested field and state matrix, including preservation of unrelated work on rollback, concurrent cancellations/timeouts, two connections, and persistent workers. Verify error codes and invariants in DevKit and CI.
3. Evaluate the integrated version under paired load with the same contract per database, keeping SQLite separate. The earlier A/B improved median latency but did not pass the MariaDB P99 gate. Fixing semantics alone does not clear that gate or justify a new default.

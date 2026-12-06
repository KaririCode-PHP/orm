# ADR-006: Advisory Lock Concurrency

**Status:** Accepted
**Date:** 2026-03-08
**Authors:** Walmir Silva

## Context

Aggregate root operations require serialised access per-entity — concurrent modifications to the same notification must be sequenced. `SELECT ... FOR UPDATE` locks the row but requires knowing the row exists; advisory locks decouple locking from row existence.

## Decision

Delegate advisory lock semantics to `TenantStrategy`:

- **PostgreSQL:** `pg_advisory_xact_lock(key)` — transaction-scoped, auto-releases at COMMIT/ROLLBACK.
- **MySQL:** `GET_LOCK(name, timeout)` — session-scoped; the strategy records acquired locks and the connection releases them (`RELEASE_LOCK`) when the outermost transaction commits or rolls back, giving the same transaction-scoped semantics as PostgreSQL.
- **SQLite/Null:** No-op — returns true, callers proceed without serialisation.

Lock keys are derived from entity identifiers (e.g., XOR-folding UUID high/low bits). The `Connection::acquireAdvisoryLock()` and `tryAdvisoryLock()` methods delegate to the active strategy.

## Alternatives Considered

- **SELECT ... FOR UPDATE:** Requires the row to exist. Cannot lock before INSERT. Rejected as primary mechanism.
- **Application-level mutex (flock, Redis):** External dependency. Rejected for core ORM.

## Consequences

- Per-aggregate serialisation without row-level locks.
- PostgreSQL: zero explicit release code — transaction boundary handles it.
- MySQL locks no longer leak across requests in long-running workers: they are released at the end of the outermost transaction.
- A lock that cannot be acquired before the timeout throws `TransactionException` (5234; 9154 before the renumbering of ADR-015) instead of letting the caller proceed unserialized.
- `NullTenantStrategy` makes testing trivial — no lock infrastructure needed.
- Verified with two real sessions on PostgreSQL 16 and MariaDB 10.11 (exclusivity, release at COMMIT, MySQL timeout → 9154, now 5234).

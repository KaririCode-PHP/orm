# Multi-Database A/B: Fetch, Lock, and Hydrate in One Query

## Decision

**Do not make the prototype the default or expose it as a production API.** The single-query path reduced typical reservation cost on all three servers with row-level locking, but showed no proven P99 benefit. On MariaDB, it exceeded the +5% tolerance in both campaigns, although only the first had an exploratory interval entirely above zero. There is also a correctness blocker independent of performance: the prototype reuses an already managed object even when its value differs from the value in the row the database just locked.

## Comparison

16 AB/BA pairs per database, with 240 valid operations per arm. P50 and P99 are medians of per-arm percentiles; the Δ columns show median **within-pair** differences. Do not divide the unpaired medians to recalculate Δ.

| Database | Reservation P50 A → B | Paired Δ P50 | Paired Δ P99 | Inventory queries per arm A → B |
|---|---:|---:|---:|---:|
| PostgreSQL 17.12 | 1.426 → 1.317 ms | **−7.3%** | −14.4% | 144 → 72 |
| MySQL 8.4.13 | 1.327 → 1.243 ms | **−8.6%** | −1.2% | 144 → 72 |
| MariaDB 10.11.19 | 1.184 → 1.089 ms | **−7.3%** | **+36.5%** | 144 → 72 |
| MariaDB 10.11.19, rerun on a fresh cluster | 1.029 → 0.961 ms | **−8.2%** | **+9.7%** | 144 → 72 |
| SQLite 3.46.1 | Same path in both arms | Not applicable | Not applicable | 144 → 144 |

Reservation P50 improved in 15/16 pairs on PostgreSQL, 11/16 on MySQL, 12/16 in the primary MariaDB run, and 16/16 in the MariaDB rerun. The exploratory 95% interval for MariaDB's Δ P99 was **+10.0% to +100.0%** in the primary run and **−14.7% to +42.3%** in the rerun. The median regressed both times, but by different amounts. Do not use these intervals to estimate production performance or average across databases to mask the discrepancy.

SQLite was included in validation: results matched, and the lab's serialized-writer strategy blocked the concurrent write. Because SQLite has no row-level `SELECT FOR UPDATE`, the candidate does not attempt to combine the queries and uses exactly the same path as arm A. The write guard is part of the experiment, not a current ORM API. [SQLite transactions](https://www.sqlite.org/lang_transaction.html) · [MySQL locking reads](https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html) · [MariaDB FOR UPDATE](https://mariadb.com/docs/server/reference/sql-statements/data-manipulation/selecting-data/for-update) · [PostgreSQL locks](https://www.postgresql.org/docs/17/explicit-locking.html).

## Correctness Blocker

With the Identity Map already populated, the following sequence was run against real PostgreSQL, MySQL, and MariaDB instances:

1. An entity was loaded with an inventory quantity of **100** and remained managed.
2. Another legitimate session updated the quantity to **99** and committed.
3. The original session began a new transaction and acquired the lock; the locking SELECT returned **99**.
4. The current hydration path reused **the same instance**, which still held **100**, on all three databases.

The stale instance was not used to change inventory: the sentinel only compared it with the locked row and rolled back the transaction. The timed prototype starts each operation without a previously loaded entity and checks value parity, so that favorable result does not cover the case above. Adding FOR UPDATE or calling a different hydrator is not enough. An API must specify what happens on a hit: preserve object identity, update the snapshot of a demonstrably clean entity when the contract calls for a refresh, and never silently overwrite local changes. For a first implementation, restrict the combined lookup to a confirmed miss and define an explicit, documented path for already managed entities: either a conflict error or an explicitly requested refresh that does not automatically discard changes.

## Equivalence and Environment

- **Counts:** 128 arms and 30,720 operations in the primary campaign, plus 32 arms and 7,680 operations in the MariaDB rerun. Total: **38,400 operations**, **9,600 committed reservations**, and **1,920 expected rollbacks**, with parity and reconciliation across all pairs. These were closed-loop client operations in a synthetic scenario. They do not measure capacity, HTTP load, arrival spikes, or P99 under saturation.
- **Functional validation:** All databases exercised reservation, replay, conflict, insufficient inventory, tenant scope, rollback after flush/outbox, and blocking of a concurrent write. PostgreSQL used native RLS with a non-owner application login; all databases used parameterized predicates in the shared layer. This does not certify the full native tenancy adapter on MySQL or MariaDB.
- **Durability in this setup:** ext4 storage; PostgreSQL with fsync, synchronous_commit, and full_page_writes; InnoDB with innodb_flush_log_at_trx_commit=1 and no binary logging on the standalone instance; SQLite with WAL and synchronous FULL. A and B were compared **within** each database with the same settings, so PostgreSQL did not receive preferential treatment in the comparison.
- **ORM baseline:** `211757d53c46e80e7b63d789fbbc364fd7dee0ec` plus only the hydration blob from `4be4f47eaa509ec96a6970062548255f76c875cc`. PHP 8.4.28. Lab arm B hydrates through an internal method using ReflectionMethod to preserve the UoW, snapshot, and flush without changing production code.
- **Promotion requirements:** Fix the Identity Map contract and use DevKit/CI to test pending local edits, composite primary keys and versions, lock timeouts and deadlocks, partial rollback, and outer commit. Then repeat A/B under realistic load and contention on the same databases. Do not ship an optimization simply because it worked on PostgreSQL.

The evidence files include per-arm logs, per-database manifests, warm-gate results, scripts, preconditions, and hashes. No changes were merged, no tags were published, and no production database was used.

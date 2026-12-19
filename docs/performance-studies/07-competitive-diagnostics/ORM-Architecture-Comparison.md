# Where Doctrine and Eloquent Have the Edge, and Where KaririCode Spends Time

## Decision

**Two architectural costs are visible; neither alone explains P99.** KaririCode rereads inventory to hydrate the entity after locking the row, and spends slightly more time submitting managed writes. Eliminating the reread consistently cut reservation service time in paired runs but **did not** stabilize end-to-end P99 under high load. Worker queuing still amplifies tail latency. Develop the locking-read API, but do not promote this prototype as a capacity improvement.

## What Was Actually Compared

- KaririCode ORM: baseline `211757d53c46e80e7b63d789fbbc364fd7dee0ec` plus the hydrator from `4be4f47eaa509ec96a6970062548255f76c875cc`. Doctrine ORM 3.8.0/DBAL 4.6.0; Illuminate Database/Eloquent v13.48.0. These are ORMs and adapters, not the full Symfony and Laravel frameworks.
- The [ORM #21](https://github.com/KaririCode-PHP/orm/pull/21) harness was pinned to `f205600d77165d97466b74f24bf4cea647f6dd7c`, with per-stage instrumentation, one experimental arm, and 20 warm-up reads plus 12 rolled-back writes per worker. Workload: 70% catalog reads, 25% reservations, and 5% rollbacks; 50,000 items per tenant; two tenants; real PostgreSQL isolation with a non-bypass application login; idempotent reservations; and outbox reconciliation.
- PostgreSQL 17.12 and PHP 8.4.28, TCP loopback with WAL and data on ext4, durability enabled, four workers, and PostgreSQL pinned to two logical CPUs. Four counterbalanced blocks per rate, 5 seconds at 500 ops/s and 8 seconds at 1,750 ops/s. This is an instrumented diagnosis, not throughput certification. For verified capacity, see the earlier uninstrumented campaign (all three ORMs passed at 1,750 ops/s).
- Stage timings include calls to the database and PHP work unless explicitly marked as PostgreSQL metrics. The persistence stage includes `flush()`, savepoints, and in-memory reconciliation for the Data Mapper, or two `save()/create()` calls for Active Record. In both Data Mappers, the flush does not finalize the write: durability comes at the outer COMMIT. These timings cannot attribute the initial latency spike to CPU, locking, WAL, or another cause without additional evidence.

## Trade-offs by Code Path

| Capability | Doctrine | Eloquent | KaririCode |
|---|---|---|---|
| Catalog | DQL and managed mapping; this scenario caches query compilation, not rows. | Builder, collection, and one Model per row; casts and original attribute state. | Specification-based builder and repository path, with managed hydration and snapshots; produces a cursor that the output adapter discards. A separate ReadModelQuery is available for read-only lists. |
| Native locking lookup | On an Identity Map miss, `EntityManager::find(..., LockMode::PESSIMISTIC_WRITE)` can hydrate and lock in the same SELECT inside a transaction; a hit follows its own path. | Eloquent can forward Query Builder's `lockForUpdate()`, combining it with selection and hydration. | No such repository API was found in the examined revision. The experimental arm passed the actual locked row through the normal internal hydration, Identity Map, and UoW pipeline without changing the public API. |
| Writes | Unit of Work, changesets, SQL persisters, and a savepoint when a transaction already exists; DBAL does not build a named statement for parameterless control commands. | Active Record sends UPDATE and INSERT directly within the adapter transaction, **without a savepoint on this path**. | Unit of Work, changesets before and after hooks where necessary, savepoints, and callbacks preserved until the outer commit is confirmed. |
| Large batches | Explicit tracking is an option alongside the implicit default; the persister reuses an INSERT statement when writing a group. | Query Builder supports bulk insert/upsert with semantics distinct from per-Model operations. | Groups eligible homogeneous INSERTs and has already shown an advantage on that workload. The one-reservation-at-a-time workload did not exercise it. |

Primary sources: [Doctrine EntityManager 3.8.0](https://github.com/doctrine/orm/blob/3.8.0/src/EntityManager.php#L276-L381), [Doctrine query cache](https://github.com/doctrine/orm/blob/3.8.0/src/Query.php#L206-L253), [DBAL execution](https://github.com/doctrine/dbal/blob/4.6.0/src/Connection.php#L891-L909), [Illuminate lockForUpdate](https://github.com/illuminate/database/blob/v13.48.0/Query/Builder.php#L3444-L3464), [Illuminate Model save](https://github.com/illuminate/database/blob/v13.48.0/Eloquent/Model.php#L1428-L1466), [KaririCode UnitOfWork](https://github.com/KaririCode-PHP/orm/blob/211757d53c46e80e7b63d789fbbc364fd7dee0ec/src/Core/UnitOfWork/UnitOfWork.php#L311-L451).

## Observed Results

**32 arms**, **264,000 operations**, **66,000 committed reservations**, and **13,184 expected rollbacks**, with zero errors or dropped arrivals and successful inventory/outbox reconciliation in every arm. One Doctrine arm at 1,750 ops/s exceeded the latency threshold (157.96 ms overall P99) and was retained in the sample. A dropped arrival is not the same as an operation that completed beyond the SLO.

| Rate | Path | Overall P99 (ms) | Catalog P99 (ms) | Reservation P99 (ms) | Reservation service P99 (ms) |
|---:|---|---:|---:|---:|---:|
| 500 | KaririCode | 3.37 | 2.06 | 4.75 | 4.56 |
| 500 | Doctrine | **2.61** | 1.47 | 3.67 | 3.57 |
| 500 | Eloquent | 2.88 | 1.58 | 3.82 | 3.57 |
| 500 | KaririCode, single read | **2.61** | **1.39** | **3.44** | **3.27** |
| 1,750 | KaririCode | 5.30 | 4.52 | 6.36 | 4.48 |
| 1,750 | Doctrine | 11.25 | 10.73 | 12.28 | 4.41 |
| 1,750 | Eloquent | 9.60 | 8.94 | 11.08 | 4.85 |
| 1,750 | KaririCode, single read | **4.55** | **3.79** | **5.83** | **3.92** |

**Write costs at 1,750 ops/s:** medians of per-arm P50, in milliseconds.

| Reservation stage | KaririCode | Doctrine | Eloquent | KaririCode, single read |
|---|---:|---:|---:|---:|
| Lock the row and read inventory | 0.170 | 0.169 | 0.177 | 0.167 |
| Load the entity/model after locking | **0.202** | 0.242 | 0.284 | **0.018** |
| Submit persistence (flush/save) | **0.661** | 0.545 | 0.591 | 0.678 |
| Outer commit | 0.349 | 0.356 | 0.363 | 0.358 |

The slowest individual stage by median on the KaririCode path was **submitting the flush**; it took about 0.12 ms longer than Doctrine's at this load. That includes processing and SQL and does not isolate one Doctrine feature as the cause. The reread was the clearest opportunity for a narrowly scoped change: **0.202 → 0.018 ms** in the post-lock stage. The prototype did not eliminate flush cost or the outer transaction.

With a single read, typical reservation service time fell **8.6% on a paired basis** at both rates (4/4 pairs each). Reservation **service P99** fell **10.6% on a paired basis at 1,750 ops/s**, in 4/4 pairs. However, **end-to-end** reservation P99 improved **24.8% on a paired basis at 500 ops/s** (3/4 pairs) but **regressed 5.5% at 1,750 ops/s** (only 1/4 pairs improved), even though the unpaired per-arm median fell from 6.36 to 5.83. The two measures answer different questions: grouped medians versus contrasts within the same block. Among the slowest 1% of operations at 1,750 ops/s, the median share of latency before service began was approximately 43% for the KaririCode control, 90% for Doctrine, and 73% for Eloquent in this round. Queuing demonstrably amplifies latency; the cause of the initial delay was not established.

In the earlier uninstrumented campaign at 1,750 ops/s, Doctrine had the lowest overall P99 (**3.42 ms**), followed by Eloquent (**4.20**) and KaririCode (**6.71**), with the same verified capacity on the tested load grid. In this short round, the ranking reversed under load. Catalog P99 moved even in the prototype, although the change only affected reservations. That is consistent with shared-worker interference and variation between blocks, not proof that the new API makes catalog reads faster. Do not declare a universal winner.

**Independent server count, first 500 ops/s block.** Each of the three controls ran **797** inventory `SELECT … FOR UPDATE` queries and **797** additional primary-key inventory reads. The prototype ran 797 locking queries and **zero** rereads. The 797 includes rolled-back warm-up operations, which were identical across arms. Both KaririCode arms and Doctrine issued **797 SAVEPOINT + 797 RELEASE** statements; Eloquent issued **zero**. All preserved the same reservation/outbox flow. The extra round trip is avoidable, but it is not a KaririCode-only disadvantage in the earlier benchmark: the adapters shared it. The competitors' product advantage is native composition rather than requiring two queries or a manual path.

## What to Change and What to Keep

1. **Build a repository operation that fetches and locks the entity through the same hydration pipeline.** Require an active transaction and preserve scope, tenancy, and dialect-specific locking. Define what happens on an Identity Map hit so returning the entity neither skips the lock nor yields stale values. Cover reentrancy, lock timeout, deadlock, partial and outer rollback, and reset. Missing rows, rows hidden by RLS, and insufficient inventory must preserve the business case's semantics. Do not expose ReflectionMethod; it only keeps the experimental diff small.
2. **Run an idiomatic competitive A/B:** enable `find(..., PESSIMISTIC_WRITE)` and `lockForUpdate()` for the competitors under the same states and with the same side effects. Only then assess the competitive value of a public KaririCode API. Run 60 seconds per arm, add a hot-spot scenario alongside uniform access, remove heavy per-stage instrumentation, and retain operation-specific SLOs.
3. **If tail latency persists:** collect CPU wait per worker, lock data, and WAL data in independent diagnostic runs. The [pg_stat_statements documentation](https://www.postgresql.org/docs/17/pgstatstatements.html) distinguishes server-side metrics from effects due to the network, driver, and queue. Do not remove durable commit, savepoints, callbacks, or quarantine to match Eloquent's shorter path.
4. **Treat reads and batch writes as distinct workloads:** measure equivalent projections and a 1,000-item batch write without presenting the result as an improvement in single-reservation P99.

No production code was changed. The package contains statistics, hashes, raw data, and the lab adapter.

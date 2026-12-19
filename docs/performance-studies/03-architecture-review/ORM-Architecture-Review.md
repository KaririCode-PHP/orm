# KaririCode ORM: where to tackle tail latency

**December 19, 2026 | Code review, raw trace analysis, and isolated microbenchmarks**

## Verdict

Prioritize **the transactional write path**, not a hydrator rewrite. In the uniformly distributed workload at 1,750 operations/s, KaririCode had the lowest median read service time (0.604 ms) but the highest end-to-end read P99 (5.808 ms). Reservation service P99 was higher (4.375 ms versus Doctrine's 3.605 ms), making that path the most promising area to investigate. The trace confirms that delays propagated within the same worker; it does not identify whether PHP, OS scheduling, locks, or WAL slowed the operation that started the queue.

The first intervention to validate is **changing how internal, parameterless savepoint commands execute**, without removing savepoints or changing when a commit becomes final. Another opportunity for applications is to avoid managing entities when an API only needs a projection. Measure that in a separate workload with the same guarantees and response for all three ORMs.

## 1. Scope of the review

- **KaririCode:** main `211757d53c46e80e7b63d789fbbc364fd7dee0ec` plus the hydrator source from #23, `4be4f47eaa509ec96a6970062548255f76c875cc`. The benchmark overlay has Git tree `2d0b7916efe702e853fec906c03ae2264021b0d4`.
- **Doctrine ORM 3.8.0:** `243f25157055d553da52d7c4bbe73c4623dadc61`; **DBAL 4.6.0:** `1b56fbfb22704712786fea81ff4bb156fcc6427e`.
- **Illuminate Database/Eloquent 13.48.0:** `d684b2e08f29b0fb5957cbc99423eaf23dc96e43`. This is not a comparison of full frameworks.
- **Harness:** [ORM #21](https://github.com/KaririCode-PHP/orm/pull/21), `f205600d77165d97466b74f24bf4cea647f6dd7c`. The review examined the adapter implementations, not just the framework descriptions.
- **Data:** 90 raw files verified with SHA-256; 972,000 arrivals, 6 rotated blocks per ORM at each of the five rates, 8 seconds per arm, and 4 workers. PostgreSQL 17.12, PHP 8.4.28, WAL with `fsync` and `synchronous_commit` enabled, and ext4 storage. This review reanalyzes the previous run; it does not constitute a second capacity run. The microbenchmarks are new and are reported separately.

## 2. The three architectures

| Dimension | KaririCode | Doctrine | Eloquent |
|---|---|---|---|
| Model | Data Mapper: typed entities, attribute-based metadata, and an in-memory registry that supports compilation. | Data Mapper: EntityManager, attribute-based metadata in this setup, persisters, and a cache for DQL compilation. | Active Record: the Model encapsulates attributes, casts, persistence, and events; queries hydrate models. |
| Managed reads | Hydrates the row, extracts a snapshot, and registers the entity with the Identity Map and UoW; relationships and `postLoad` events follow the contract. The page produces a cursor. | ObjectHydrator and UnitOfWork materialize a managed entity, recognize existing instances, and retain original data. | `getModels()` hydrates each row and `newFromBuilder()` sets the model's original attributes. This route does not use a global Identity Map. |
| Benchmark write path | `persist()` schedules the reservation. `flush()` handles cascades, snapshot comparisons, callbacks, and ordered writes; changes may be recalculated after hooks. | `persist()` schedules the entity; `flush()` computes changesets, orders operations, and sends SQL through persisters. Both implicit and explicit tracking are supported; the fixture uses implicit tracking. | `save()` chooses insert or update and immediately sends the entity's SQL; `create()` persists another entity. Both run within the adapter's transaction; there is no overall flush. |
| Transactions in this workload | Outer transaction plus a savepoint for the flush; confirmation, callbacks, and quarantine follow the connection contract. | Outer transaction plus a savepoint for the flush; DBAL creates and releases savepoints, but uses `exec()` when there are no parameters. | One outer transaction with no savepoint on this route. The API supports nesting, but the fixture does not use it. |
| Batches | Flush already groups eligible homogeneous inserts; it requires at least two inserts and preserves constraints. | The basic persister reuses the statement for the group but executes one INSERT per entity. | Query Builder supports bulk insert and upsert. Compare that in a separate workload that accounts for differences in events and models. |

Sources: [KaririCode repository and hydration](https://github.com/KaririCode-PHP/orm/blob/4be4f47eaa509ec96a6970062548255f76c875cc/src/Core/Repository/AbstractRepository.php#L768-L815), [KaririCode UnitOfWork](https://github.com/KaririCode-PHP/orm/blob/4be4f47eaa509ec96a6970062548255f76c875cc/src/Core/UnitOfWork/UnitOfWork.php#L311-L451), [Doctrine UnitOfWork](https://github.com/doctrine/orm/blob/243f25157055d553da52d7c4bbe73c4623dadc61/src/UnitOfWork.php#L877-L910), [Doctrine BasicEntityPersister](https://github.com/doctrine/orm/blob/243f25157055d553da52d7c4bbe73c4623dadc61/src/Persisters/Entity/BasicEntityPersister.php#L242-L266), [Eloquent Model](https://github.com/illuminate/database/blob/d684b2e08f29b0fb5957cbc99423eaf23dc96e43/Eloquent/Model.php#L1428-L1466), [Eloquent Builder](https://github.com/illuminate/database/blob/d684b2e08f29b0fb5957cbc99423eaf23dc96e43/Eloquent/Builder.php#L935-L962).

**Limits of equivalence.** The business outcome is the same, but the implementations differ. All three use real PostgreSQL RLS, with locking and outbox writes handled by the benchmark's shared layer. The fixture **does not** test each ORM's event or relay pipeline or KaririCode's native tenant adapter. After locking stock, all ORMs read it again to load the entity or model; PDO does not need the second read. The read paths are also asymmetric: all three fetch 21 rows and return 20, but only KaririCode extracts and serializes the next cursor, which the adapter then discards. To compare complete APIs, have every implementation return the same token. To compare hydration alone, have none build it. A reservation with one INSERT does not exercise KaririCode's automatic batching. The earlier 1,000-record test (4 versus 1,000 INSERTs in that case) is a separate workload.

## 3. What P99 reveals

Median P99 across the 6 arms per ORM at 1,750 operations/s, in ms:

| Metric | KaririCode | Doctrine | Eloquent |
|---|---:|---:|---:|
| End-to-end: all operations | 6.706 | **3.419** | 4.205 |
| End-to-end: catalog | 5.808 | **2.234** | 3.556 |
| End-to-end: reservation | 8.712 | **3.969** | 5.816 |
| End-to-end: rollback | 6.289 | **3.099** | 4.333 |
| Service: catalog | 1.141 | **1.109** | 1.131 |
| Service: reservation | 4.375 | **3.605** | 3.928 |
| Service: rollback | 3.011 | **2.470** | 2.721 |

Latency is decomposed **per sample**, not by subtracting percentiles. `Start delay = start − scheduled arrival`; `service time = finish − start`. For the same worker, the portion of start delay that was already unavoidable was reconstructed as `min(delay, max(0, previous finish − current arrival))`. Among the slowest 1% of KaririCode operations, the median across arms of the individual share spent before service began was **89.3%** (**92.5%** for catalog operations). In this subset, **99.7%** of accumulated start delay overlapped with the worker still processing the previous operation (median of the per-arm shares). This distinguishes a backlog on the worker from an isolated delay in waking it. It does not establish what caused the first delay. Fixed round-robin scheduling prevents a less busy worker from taking work queued for another.

KaririCode's overall P99 was lower at 1,500/s, but the paired difference did not reliably distinguish the ORMs, and results outside that load are not monotonic. At 2,000/s, none passed every block. Do not extrapolate a universal gain to production. See [TailBench](https://people.csail.mit.edu/sanchez/papers/2016.tailbench.iiswc.pdf) for the distinction between queue and service time and [PostgreSQL 17 pg_stat_statements](https://www.postgresql.org/docs/17/pgstatstatements.html) for server-side counts, planning, and execution, not application latency.

## 4. Opportunities, in priority order

### P1. Execute internal savepoint SQL directly without changing semantics

[KaririCode Connection](https://github.com/KaririCode-PHP/orm/blob/4be4f47eaa509ec96a6970062548255f76c875cc/src/Core/Connection/Connection.php#L254-L318) creates and releases savepoints through `executeStatement()`, which calls `PDO::prepare()->execute()` even without bindings. [Doctrine DBAL](https://github.com/doctrine/dbal/blob/1b56fbfb22704712786fea81ff4bb156fcc6427e/src/Connection.php#L891-L909) uses `exec()` in that case, including when it [creates or releases savepoints](https://github.com/doctrine/dbal/blob/1b56fbfb22704712786fea81ff4bb156fcc6427e/src/Connection.php#L1161-L1189). This is a concrete difference in the path where KaririCode trailed.

**New microbenchmark on real PostgreSQL 17.12 over loopback TCP and PHP 8.4.28:** creating and releasing a savepoint dropped from **114.14 to 37.40 µs per pair**, a median paired reduction of **66.8%** over 24 AB/BA pairs of 1,000 cycles per mode. Both paths preserved partial and outer rollback in the functional test. The timed region neither writes data nor includes a durable commit. The experiment compares PDO primitives, not an ORM patch. The observed gain of about 77 µs supports a small patch, but does not by itself explain the full P99 gap.

**Proposed change:** run a focused experiment on internal transaction-control commands with names generated by the ORM. Do not change user SQL or how savepoints are released. Preserve the order of transaction-depth changes, callback promotion or discard, the original error, the retry policy, and quarantine behavior. Test PHP with SQLite, PostgreSQL, MySQL, and MariaDB, covering outer and partial rollback, indeterminate commit, failures to create, release, or roll back a savepoint, and reset. Do not remove savepoints to imitate Eloquent; that would change the contract. Do not expand this change into a general statement cache without a demonstrated gain and without accounting for open cursors, reconnection, and execution context.

### P2. Make the benchmark equivalent and test the existing projection API

For pages that do not edit records, the ORM already offers [ReadModelQuery](https://github.com/KaririCode-PHP/orm/blob/4be4f47eaa509ec96a6970062548255f76c875cc/src/Core/ReadModel/ReadModelQuery.php#L221-L237), as described in [ADR-012](https://github.com/KaririCode-PHP/orm/blob/4be4f47eaa509ec96a6970062548255f76c875cc/docs/adr/ADR-012-cqrs-read-models.md). Do not create another API yet. Add a projection workload: a DTO or read model in KaririCode, a scalar or DTO projection in Doctrine, and the Query Builder in Illuminate. Keep columns, pagination, RLS, and serialization identical, and retain managed reads as a separate diagnostic workload. For projections over tenant data, do not enable caching or bypass transaction boundaries or tenant scope just to improve a metric.

**Cursor microbenchmark on PHP 8.4.28:** the same `CursorPage::fromOverfetch()` call, the same 21 Stock objects, and the same cursor. The median went from **2.361 to 0.729 µs per page** over 24 AB/BA pairs of 50,000 pages per version (−69.1% paired). The control extracts the whole entity; the prototype applies the same conversion to the integer primary key. This saves **1.63 µs in that code path** and does not explain a gap measured in milliseconds. Do not read the ID directly from the row in the managed path without verifying semantics: the Identity Map may return an instance already in memory, and primary-key converters may define their own behavior. If promoted to a patch, cover private and readonly primary keys, custom types, aliases, preexisting state, and pagination without a next page.

### P3. Measure whether locking and flushing can avoid round trips and repeated passes

- **Reservation, after savepoints:** measure whether the repeated ORM lookup is the second-most expensive query. Hydrating the entity **from the locking read itself**, using a supported API if available, avoids re-reading after the lock. If the actual business rule fits in one atomic SQL operation, measure that alternative as a separate workload for all three ORMs, with the same effects, reconciliation, and equivalent rollback. Do not silently replace the managed flow.
- **Large flushes:** KaririCode traverses entities for cascade and synchronization, dirty checking, and events. Doctrine offers explicit tracking as an option. That matters if the real workload accumulates hundreds or thousands of entities with few changes, not when it flushes two entities. Measure 1, 50, 500, and 10,000 managed entities with 1% and 100% dirty, and test events and relationships separately. Reuse a pre-hook changeset only if callbacks, audit fields, and foreign keys can be shown not to affect it. Do not skip hooks to win a benchmark.
- **Batches:** preserve the measured native batching advantage and compare individual inserts with real batches of 50, 250, and 1,000, preserving atomicity, IDs, events, and tenant scope. Do not infer a batching advantage from a workload with one reservation.
- **Not priorities:** rewriting the hydrator, replacing the Identity Map, using `fsync=off`, rounding drop counts, or relaxing the SLO. None addresses the root-cause hypothesis while preserving the same contract.

## 5. The next experiment that determines whether to merge

1. **Separate diagnosis from certification.** Instrument `BEGIN`, RLS context, lock waits, lookup and hydration, changesets, savepoints, writes and outbox, outer commit, and reset. Correlate each operation with SQL counts, `pg_stat_activity.wait_event`, `pg_stat_wal`, CPU, and scheduling metrics. Sum durations within each sample, never across P99s. Repeat the published runs without heavyweight instrumentation.
2. **A/B comparison.** Use the same revision and operation trace, changing only savepoint execution. Rotate arms and run at least 24 pairs of 60 seconds at 1,750 and 2,000/s. Warm up writes on separate data; use identical SQL and arrival schedules; and run a calibrated producer separately from the workers. Publish a shared-queue sensitivity workload without mixing it with the historical round-robin results. Then repeat with a hot SKU and check the SLO for each operation class.
3. **Record acceptance criteria before running.** Identical stock, outbox, and tenant state; zero errors or drops; ≥99.9% valid responses within the window; overall and per-operation P99 ≤25 ms; and a reproducible paired gain in reservation and end-to-end P99 without materially worsening catalog or rollback latency. If the microbenchmark gain does not carry over end to end, do not publish it as a capacity increase. Run DevKit and the database matrix before promoting any change.

This review made no production changes, merges, or tag releases.

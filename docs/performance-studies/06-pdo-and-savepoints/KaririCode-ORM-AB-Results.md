# KaririCode ORM: savepoint and PDO A/B results

## Decision

**Do not promote any variant to the default.** Direct savepoint execution led at 1,750/s: overall P99 of 3.62 ms, 8/8 arms within SLO, and a 22.1% paired improvement in reservation P99. However, it won only 5/8 pairs, below the required 6/8, and made reservation P99 55.1% worse in the paired comparison at 2,000/s. The unnamed mode alone also lost at 2,000/s, with one arm outside the SLO. The combined mode reduced typical service time but had the worst overall P99 at 1,750/s and failed in one arm. Keep the control because no candidate won consistently, not because the control led on every metric.

## Conditions and design

- Control A: KaririCode at `211757d53c46e80e7b63d789fbbc364fd7dee0ec`, with the hydrator blob from `4be4f47eaa509ec96a6970062548255f76c875cc` (the same configuration as the previous campaign). The protocol uses the harness at `f205600d77165d97466b74f24bf4cea647f6dd7c`, with the experiment arms and write warm-up added for this study.
- B: `PDO::exec()` for internal SAVEPOINT, RELEASE, and ROLLBACK TO commands. C: unnamed parameterized mode for commands that carry bindings through the ORM connection. D: B+C. No variant changed the shared business SQL (lock, RLS context, idempotency history, and outbox writes) or the response.
- PHP 8.4.28, libpq/PostgreSQL 17.12, OPcache enabled without JIT, database on ext4, TCP loopback, Read Committed isolation, and fsync/synchronous_commit/full_page_writes enabled. Two logical CPUs for PostgreSQL and four PHP workers on CPUs 2–6. 50,000 SKUs per tenant, two tenants, and database-enforced RLS. Each arm uses a fresh schema, warms up with reads and rolled-back writes, then measures for 8 s.
- Eight counterbalanced blocks per rate, alternating between 1,750 and 2,000 ops/s. Workload: 70% catalog reads, 25% reservations, and 5% rollbacks. Stock, reservations, outbox, and arrivals were reconciled for every arm. These results are not HTTP timings, a 60-second run, or a new comparison with Doctrine and Eloquent.

## Results

**64 arms**, **960,000 arrivals**, **240,000 committed reservations**, **48,000 intentional rollbacks**, **zero errors or drops**, and successful reconciliation in every arm. Four smoke tests passed, as did four additional PostgreSQL checks covering partial rollback, release, outer rollback, and post-commit callbacks. Zero errors or drops does not mean that every operation completed within the window.

| Rate | Variant | Overall P99, ms | Reservation P99, ms | Paired reservation P99 change | SLO |
|---:|---|---:|---:|---:|---:|
| 1,750 | Control | 4.45 | 5.76 | baseline | 6/8 |
| 1,750 | Direct savepoint | **3.62** | **4.52** | **−22.1%** (5/8) | **8/8** |
| 1,750 | Unnamed PDO | 4.34 | 5.49 | −16.2% (5/8) | **8/8** |
| 1,750 | Combined | 9.71 | 11.45 | +94.4% (3/8) | 7/8 |
| 2,000 | Control | 4.81 | 5.77 | baseline | **8/8** |
| 2,000 | Direct savepoint | 11.96 | 13.86 | +55.1% (1/8) | **8/8** |
| 2,000 | Unnamed PDO | 5.38 | 6.68 | +32.3% (2/8) | 7/8 |
| 2,000 | Combined | **4.28** | **5.33** | −0.7% (4/8) | **8/8** |

The P99 columns show medians of arm-level percentiles. The change column shows the median percentage change calculated **within each pair**, not the ratio of the medians. The SLO includes both the completion window and latency. The parenthesized value in the change column is the number of pairs with a lower reservation P99 than the control. At 1,750/s, the control missed the time window in one arm and exceeded the latency threshold in another. The combined mode at 1,750/s and unnamed mode at 2,000/s missed the latency threshold. Direct savepoint execution was the only candidate to pass the absolute threshold in all 16 arms, but it failed the comparative threshold and thus did not qualify.

**Why the microbenchmark was not misleading:** with the combined mode at 1,750/s, typical reservation service time improved (paired P50 −16.3%), while the paired P99 time waiting to start increased by 282.3%. Less work in the typical case does not guarantee a better tail. The experiment separates service and waiting times but does not establish whether WAL, locks, scheduling, or the driver caused the first queue spike. These data also do not support publishing a performance advantage for the control over any other ORM.

## Preregistered acceptance criteria

1. Zero errors or drops; ≥99.9% of operations within the nominal window; overall and per-operation P99 ≤25 ms in every candidate arm.
2. At 1,750/s, require a median paired improvement of at least 10% in reservation P99 and at least 6/8 faster pairs. At 2,000/s, the median paired reservation P99 must not regress by more than 5%.
3. Overall, catalog, and rollback P99 must not regress by more than 5% in the median paired comparison at either rate.
4. Passing this screening would warrant longer validation, not a default change without the matrix and failure and compatibility tests. Bootstrap intervals are diagnostic with n=8 and do not replace the gate.

## Opportunities worth pursuing from the literature

1. **Reduce the number of queries instead of just speeding up individual calls.** On the current benchmark path, the stock lock reads `available`, then the ORM queries the same row again to hydrate it before `flush()`. A locking read that also hydrates the entity would eliminate one query from the write path. Another option, in a separate explicit-command track, is `UPDATE … WHERE estoque suficiente … RETURNING`: one round trip can apply the change and return remaining stock. [PostgreSQL documents RETURNING](https://www.postgresql.org/docs/17/dml-returning.html) as a way to retrieve modified data without an additional query. Its [Read Committed semantics](https://www.postgresql.org/docs/17/transaction-iso.html#XACT-READ-COMMITTED) explain how the condition is re-evaluated against a concurrently updated row. **Do not remove the lock or domain rules without proving equivalence:** distinguish a missing SKU from insufficient stock and preserve replay/conflict behavior, tenant isolation, outbox writes, and full rollback. Test a hot SKU before promotion. Do not claim that an explicit command improves managed ORM performance if it bypasses the ORM hooks.
2. **Reduce the number of entities entering the Unit of Work.** [Doctrine's change tracking policy](https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/change-tracking-policies.html) offers an explicit alternative to implicit scans. For catalogs and reports, start with KaririCode's existing read models: preserve the response and tenant boundary without using an Identity Map or snapshots. For large write sessions, explicit tracking is an opt-in experiment, not a silent replacement. In the earlier microbenchmark, reusing metadata improved large clean flushes, but it cannot explain the gains or losses in reservations touching only a few objects.
3. **Separate queueing from service and calibrate the impact of schemas and the four workers.** [TailBench](https://people.csail.mit.edu/sanchez/papers/2016.tailbench.iiswc.pdf) describes measuring scheduled arrivals, per-operation queueing, and service time. Check whether a real P50 benefit frees worker capacity rather than attributing a scheduler or database spike to the ORM. Measure `pg_stat_statements`, locks, and WAL in a diagnostic track without adding overhead to the certification run. Repeat with a hot SKU, 60 s per arm, and a separate load generator. Do not use duplicate requests to hedge write-tail latency.

## Artifacts

The bundle contains all 64 compressed traces with digests, manifests, raw metrics, per-operation service analysis, criteria recorded before the run, the code for the experiment arms, and reproduction scripts. No production code or CI rules changed.

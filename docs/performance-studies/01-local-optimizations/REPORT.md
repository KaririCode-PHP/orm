# KaririCode ORM: performance investigation and fixes

Baseline: ORM v8.1.1 `baeb99a1910cdbb9b77cb3d86bc405ba72e34413`. Timing measurements used PHP 8.4.28 with CLI OPcache enabled and JIT disabled, PostgreSQL 17.12 over local TCP, laboratory data, separate processes for repeat runs, and AB/BA ordering. The code is available in the PRs below. None of these figures represents a capacity record or a claim about PHP over HTTP.

## PR #22: preserve the row returned by PDO

[PR #22](https://github.com/KaririCode-PHP/orm/pull/22) and [CI](https://github.com/KaririCode-PHP/orm/actions/runs/50492786620). PDO already returns an associative row; the implementation copied its keys and values in three array operations. Removing that reconstruction does not remove ORM checks, identity guarantees, RLS, or transactions. The tests compare types, null values, key order, numeric and duplicate aliases, and end-of-results behavior with native PDO on the same driver.

| Path | Baseline → candidate | Paired effect | 95% CI (block bootstrap) |
|---|---:|---:|---:|
| fetchAll, 20 rows | 0.123 → 0.122 ms | −5.2% | −8.1% to +15.9% |
| fetchAll, 500 rows | 0.494 → 0.298 ms | −40.5% | −41.3% to −32.0% |
| fetchAll, 10,000 rows | 7.414 → 3.930 ms | −46.6% | −47.9% to −44.7% |
| Consume a stream of 10,000 rows | 8.937 → 4.866 ms | −44.3% | −49.6% to −42.3% |

Each workload has 16 independent pairs; inner-loop measurements are summarized by the median within each process. The percentage estimates are the medians of the paired changes, not ratios of the two marginal medians. For the 10,000-row fetch, incremental peak PHP heap usage went from 8,933,560 to 5,173,104 bytes; this is not RSS. The SELECT returns text, decimal, and null values, and the benchmark checks the count and sum. PostgreSQL 16, MySQL 8.4, and MariaDB 10.11 passed in CI. Cachegrind passed the official 1% threshold (OPcache +0.42%; JIT −0.84% against the unchanged versioned baseline).

### End-to-end flow at a fixed rate of 500 arrivals/s

The experiment reused the PR #21 fixture: 12 pairs, 500 operations per arm, 12,000 total arrivals, zero errors, zero drops, and stock and outbox reconciliation. Median P99 across blocks went from 3.125 to 2.518 ms. The observed paired change had a 95% CI of −28.1% to +23.7%; it does not establish an end-to-end improvement. Two runs per arm finished 499 of 500 operations within the 1 s window: **neither arm met a 99.9% in-window criterion in every block**, despite no drops and a P99 below 25 ms. This experiment did not search for saturation. The gain is clear for large reads and inconclusive for small pages and the full flow.

## PR #23: build the snapshot without two intermediate arrays

[PR #23](https://github.com/KaririCode-PHP/orm/pull/23). Converters, types, keys, order, and the embeddable path are preserved; reflection-based extraction of scalar fields makes one pass over the columns. The change does not assume a raw row is equivalent to an object and does not remove snapshots or dirty checking. The round-trip test compares the entire array, including JSON and UTC values.

Isolated extraction of 10,000 objects across 16 pairs per fixture: 3 fields, 23.09 → 19.40 ms (−16.3% paired); 8 fields with JSON, a date, and a null, 58.06 → 52.90 ms (−10.9% paired). Both implementations returned the same digest in every arm. Timings are for the prototype of the same code path, before the mechanical named-arguments adjustment required by the ARFA test. Do not extrapolate these figures to query latency. Cachegrind showed fewer instructions for the prototype in the hydration and extraction workload; the official gate uses the unchanged threshold.

## Reproduction

Install the root Composer dependencies in two checkouts or worktrees, then run `php paired-pg.php /checkout/base /checkout/fetch-candidato` on a disposable local cluster with `orm_bench`, port 55477, and the `bench_owner` seed role. Verify the isolation setup and do not use a production database. `paired-load.php` uses the `benchmarks/postgresql` directory from PR #21 in each checkout and the `ORM_BENCH_*` environment variables documented in the benchmark. Run `snapshot.php ROOT short` and `snapshot.php ROOT wide` to measure extraction; alternate execution order across processes and compare the digests before analyzing timings. The raw data retain block IDs, rates, errors, arrivals, timings, heap usage, and state verification.

Next, isolate the SQL/round-trip cost and queueing pressure of the full checkout flow before optimizing parts of RLS or the UoW. Do not disable guarantees for speed.

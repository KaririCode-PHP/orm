# Full capacity report: KaririCode ORM

PHP CLI 8.4.28 · PostgreSQL 17.12 on ext4 with fsync and synchronous commit · four workers · 50,000 items per tenant · open-loop offered load.

Results are for the catalog and reservation workflow over local TCP. Each row represents six independent eight-second arms; setup, warmup, and verification were outside the measurement window. The SLO was p99 ≤ 25 ms overall and for each operation, ≥99.9% valid responses in the window, and zero errors, drops, or state violations.

**Total:** 972,000 arrivals, 0 errors, 0 drops, 243,000 confirmed reservations, and 48,600 intentional rollbacks, with reconciliation for each arm.

## Observed capacity within the SLO

| ORM | Highest offered rate that passed all 6 blocks | Next step that failed |
|---|---:|---:|
| KaririCode | 1,750 ops/s | 2,000 ops/s |
| Doctrine | 1,750 ops/s | 2,000 ops/s |
| Eloquent | 1,750 ops/s | 2,000 ops/s |

An offered rate passed only if it met the criteria in all six blocks. A lower step can fail due to an isolated tail spike even when a higher step passes. We did not interpolate a monotonic curve or treat this result as a production guarantee.

## Latency and throughput matrix

p50/p95/p99 are medians of the per-arm percentiles (milliseconds), not percentiles of pooled samples. “Worst p99” is the highest p99 among the six arms. Valid responses/s counts completions only in the nominal window.

| Offered rate | ORM | SLO | p50 | p95 | p99 | Worst p99 | Valid responses/s, median / minimum | Errors / drops |
|---:|---|---:|---:|---:|---:|---:|---:|---:|
| 500 | KaririCode | 6/6 | 0.68 | 2.00 | 2.62 | 2.73 | 500.00 / 500.00 | 0 / 0 |
| 500 | Doctrine | 5/6 | 0.79 | 1.99 | 2.80 | 114.36 | 499.94 / 499.88 | 0 / 0 |
| 500 | Eloquent | 6/6 | 0.80 | 2.04 | 2.69 | 3.26 | 500.00 / 499.88 | 0 / 0 |
| 1,000 | KaririCode | 5/6 | 0.76 | 2.16 | 8.61 | 42.90 | 999.81 / 999.75 | 0 / 0 |
| 1,000 | Doctrine | 4/6 | 0.79 | 2.11 | 8.14 | 22.58 | 999.88 / 999.75 | 0 / 0 |
| 1,000 | Eloquent | 4/6 | 0.83 | 2.27 | 10.79 | 31.70 | 999.88 / 999.63 | 0 / 0 |
| 1,500 | KaririCode | 6/6 | 0.74 | 2.22 | 3.03 | 16.32 | 1,499.75 / 1,499.50 | 0 / 0 |
| 1,500 | Doctrine | 6/6 | 0.78 | 2.14 | 5.30 | 12.06 | 1,499.81 / 1,499.75 | 0 / 0 |
| 1,500 | Eloquent | 6/6 | 0.84 | 2.32 | 5.41 | 16.29 | 1,499.88 / 1,499.75 | 0 / 0 |
| 1,750 | KaririCode | 6/6 | 0.77 | 2.43 | 6.71 | 11.64 | 1,749.75 / 1,749.50 | 0 / 0 |
| 1,750 | Doctrine | 6/6 | 0.80 | 2.22 | 3.42 | 4.25 | 1,749.75 / 1,749.63 | 0 / 0 |
| 1,750 | Eloquent | 6/6 | 0.84 | 2.31 | 4.20 | 11.68 | 1,749.75 / 1,749.50 | 0 / 0 |
| 2,000 | KaririCode | 5/6 | 0.81 | 2.60 | 6.18 | 36.07 | 1,999.75 / 1,999.50 | 0 / 0 |
| 2,000 | Doctrine | 5/6 | 0.83 | 2.69 | 12.22 | 46.21 | 1,999.75 / 1,999.63 | 0 / 0 |
| 2,000 | Eloquent | 4/6 | 0.91 | 2.66 | 5.16 | 52.91 | 1,999.75 / 1,994.25 | 0 / 0 |

## Tail latency diagnosis

| Offered rate | ORM | Catalog p99 | Reservation p99 | Rollback p99 | Queue p99 | Service p99 | Violations by type |
|---:|---|---:|---:|---:|---:|---:|---|
| 500 | KaririCode | 1.21 | 4.10 | 2.38 | 0.12 | 2.46 | None |
| 500 | Doctrine | 1.65 | 4.02 | 2.60 | 0.13 | 2.60 | p99-all:1, p99-read:1, p99-buy:1, p99-rollback:1 |
| 500 | Eloquent | 1.46 | 3.95 | 3.16 | 0.12 | 2.53 | None |
| 1,000 | KaririCode | 6.57 | 13.61 | 6.96 | 4.61 | 2.53 | p99-all:1, p99-read:1, p99-buy:1, p99-rollback:1 |
| 1,000 | Doctrine | 6.26 | 11.80 | 5.49 | 4.35 | 2.49 | p99-buy:2 |
| 1,000 | Eloquent | 9.45 | 14.11 | 11.48 | 6.93 | 2.59 | p99-all:1, p99-read:1, p99-buy:2, p99-rollback:1 |
| 1,500 | KaririCode | 1.96 | 4.13 | 3.10 | 0.49 | 2.55 | None |
| 1,500 | Doctrine | 4.11 | 6.76 | 3.67 | 2.72 | 2.44 | None |
| 1,500 | Eloquent | 4.14 | 7.01 | 4.44 | 2.75 | 2.83 | None |
| 1,750 | KaririCode | 5.81 | 8.71 | 6.29 | 4.42 | 3.32 | None |
| 1,750 | Doctrine | 2.23 | 3.97 | 3.10 | 1.14 | 2.73 | None |
| 1,750 | Eloquent | 3.56 | 5.82 | 4.33 | 1.90 | 2.85 | None |
| 2,000 | KaririCode | 5.47 | 7.35 | 5.93 | 4.18 | 3.34 | p99-all:1, p99-read:1, p99-buy:1, p99-rollback:1 |
| 2,000 | Doctrine | 11.71 | 13.48 | 11.17 | 10.22 | 3.25 | p99-all:1, p99-read:1, p99-buy:1, p99-rollback:1 |
| 2,000 | Eloquent | 4.49 | 6.09 | 5.46 | 3.16 | 3.35 | p99-all:2, p99-read:2, p99-buy:2, p99-rollback:2, late:1 |

Queue, service, and response times are measured per operation. Their percentiles cannot be added, and attributing a queue spike to an ORM requires a separate causal experiment.

## Paired P99 comparisons

The six complete blocks were resampled only for ORM pairs that both passed at the same load step. These exploratory intervals do not establish a universal guarantee.

| Offered rate | KaririCode vs | Paired p99 change | Exploratory 95% interval |
|---:|---|---:|---:|
| 500 | Eloquent | -3.05% | -18.23% to 5.65% |
| 1,500 | Doctrine | -6.58% | -63.41% to 244.09% |
| 1,500 | Eloquent | -32.52% | -68.35% to 285.17% |
| 1,750 | Doctrine | 96.12% | 13.89% to 277.06% |
| 1,750 | Eloquent | 18.76% | -36.91% to 172.55% |

## Files and reproduction

- `PROTOCOLO-CAPACIDADE.md`: references, commits, and criteria.
- `confirmed-ext4.jsonl` and `refine-ext4.jsonl`: manifests and per-arm results, with identifiers for each compressed trace in `raw/`.
- `confirmed-summary.json` and `refine-summary.json`: matrices and comparisons. `smoke.jsonl`: separate preliminary functional check.
- `capacity.php` and `compare-capacity.php`: PHP runner and analysis scripts. Use a disposable clone from the benchmark PR, verify the revisions listed in the protocol, and apply `orm-overlay.patch`. Install dependencies using the root and benchmark lockfiles.
- Exclude the concurrent tmpfs/ext4 exploratory run from the analysis. The confirmatory datasets consist only of the two separate ext4 runs.

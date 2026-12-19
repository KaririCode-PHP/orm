# Study 11: Reservation saturation and contention

**Decision:** Do not change the production ORM on the strength of this study. The merged Study 10 build is preserved. The tested bottleneck is capacity under concurrent writes, especially when requests converge on the same stock row, not another hydration optimization.

## Four-worker rate sweep

Commit `8a9a40138d8dbd60131257d5846f47648d4407fd`, PHP 8.4.28, PostgreSQL 17.12 over loopback TCP, ext4, fsync and synchronous commit enabled. All rates below are offered total operations/second, not committed reservations/second. Results are from six-second arms in this disposable fixture. No rate between grid points was tested.

| Offered ops/s | Uniform: SLO passes | Hot SKU: SLO passes | Uniform: reservation P99 | Hot SKU: reservation P99 |
|---:|---:|---:|---:|---:|
| 1,000 | 3/3 | 3/3 | 4.25 ms | 5.99 ms |
| 1,750 | 3/3 | 0/3 | 7.95 ms | 137.03 ms |
| 2,500 | 0/3 | 0/3 | 276.19 ms | 2,282.21 ms |
| 3,250 | 0/3 | 0/3 | 1,956.84 ms | 3,606.23 ms |
| 4,000 | 0/3 | 0/3 | 3,124.50 ms | 4,446.32 ms |

Reported latencies are medians of arm-level P99s, not pooled percentiles. The 30 arms scheduled 450,000 operations; 387,150 completed, including 270,996 committed reservations and 19,336 expected rollbacks. There were 62,850 drops at overload, zero unexpected execution errors and zero stock/outbox reconciliation failures. Dropped arrivals have no completion latency and are counted separately, never as successful fast responses.

In the hot trace at 1,750/s, the median arm reservation service P99 was **6.84 ms** while end-to-end reservation P99 was **137.03 ms**. For the actual slowest 1% of reservation observations, the median queue share across the three arms was **98.2%**. These queue observations are time spent before an execution slot becomes available, not time individually spent inside a database lock.

In a separate 2,500/s diagnostic, 388 of 849 active-backend observations in the hot profile were transaction/tuple waits while executing the locking read; in the uniform control it was 0 of 480. These samples support contention as a contributor to the hot-profile limit, not as the sole cause of all slow operations or proof of a precise lock-duration fraction.

This workload is deliberately about 70% committed-reservation attempts. It is not the 25%-reservation mix from Study 10, nor a benchmark of the maximum sustained capacity of this or another production machine.

## Operational A/B: four versus eight workers

| Profile and offered rate | 4 workers: reservation P99 / passes | 8 workers: reservation P99 / passes |
|---|---:|---:|
| Uniform, 2,500/s | 669.16 ms / 0 of 3 | 12.02 ms / 1 of 3 |
| Hot SKU, 1,750/s | 957.07 ms / 0 of 3 | 999.97 ms / 0 of 3 |

All 153,000 arrivals in this separate A/B completed, without unexpected errors or mismatches. Finishing after the offered window is not a pass. In the uniform profile, eight workers substantially reduced the median tail but one arm still failed the latency SLO and another missed the timely-completion threshold. In the hot profile, doubling workers did not qualify the load, and median service P99 rose from 10.12 ms to 23.99 ms in these repeats. The absolute P99s differ from the earlier sweep because this was a separate set of arms; use the matched A/B values for the worker decision.

**Recommendation:** Do not increase the default worker count on this evidence. For concentrated stock traffic, first evaluate bounded admission by tenant/SKU and backpressure before the write queue in the application. Keep transaction and stock invariants unchanged. For distributed traffic, eight workers are a useful retest configuration, not an approved setting. No production code, repository config, deployment or release was changed.

See [the published aggregate summary](saturation-summary.json) and the [archive inventory](../Evidence-Inventory.tsv). Raw traces and the benchmark-only patch are retained in the separate evidence ZIP.

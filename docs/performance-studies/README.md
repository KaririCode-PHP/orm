# KaririCode ORM: Index of Studies, Tests, and Decisions

**Updated December 19, 2026. Start with 10 for the merged changes and 11 for the reservation saturation decision. Studies 08–09 document the separate, unmerged locking-read proposal.**

Combining the locking read and hydration into one query reduced median reservation latency on PostgreSQL, MySQL, and MariaDB. It did not meet the cross-database P99 criterion and returned stale state on an Identity Map hit. It was not merged into main. The subsequent proof of concept handled the flat inventory entity correctly in the lab and preserved local edits. General integration and renewed load testing are still pending.

| Series | Evidence | How to use it in the next review |
|---|---|---|
| [01 - Local Optimizations](01-local-optimizations/REPORT.md) | **KaririCode-ORM-Optimization-Evidence.zip** and **ORM-Foreach-vs-Generator.zip**. [ORM #22](https://github.com/KaririCode-PHP/orm/pull/22), [ORM #23](https://github.com/KaririCode-PHP/orm/pull/23). | Batch read and isolated hydrator improvements. Do not report them as capacity gains. |
| [02 - Competitive Capacity](02-competitive-capacity/ORM-Capacity-Report.md) | Report and 90 arms covering 972,000 arrivals. [Benchmark source](https://github.com/KaririCode-PHP/orm/pull/21). | At 1,750 ops/s, all three ORMs met the capacity criteria. Doctrine had the lowest P99 at that rate. The result applies to the published workload and duration. |
| [03 - Architecture Review](03-architecture-review/ORM-Architecture-Review.md) | Architectural findings, cursor experiment, queue vs. service analysis, and the savepoint microbenchmark. | Origin of the write-path and round-trip hypothesis. Do not equate the microbenchmark with an end-to-end improvement. |
| [04 - PDO Investigation](04-pdo-investigation/PostgreSQL-PDO-Review.md) | PDO_PGSQL source review, four execution modes, and 230,400 isolated operations. | Unnamed statements remain parameterized. Reusing named statements was fastest in the microbenchmark, but can retain results or reuse a plan that is not ideal for skewed data. |
| [05 - Internal Algorithms](05-internal-algorithms/KaririCode-ORM-Algorithm-Analysis.md) | Dirty checking, DFS, JSON normalization, and metadata benchmarks. | Large-session flush and a single reservation are different workloads. Do not rewrite the DFS. The metadata memoization prototype was not promoted. |
| [06 - PDO and Savepoint A-B Test](06-pdo-and-savepoints/KaririCode-ORM-AB-Results.md) | Control, direct savepoints, unnamed PDO statements, and the combination: 64 arms and 960,000 arrivals. | No candidate passed the comparative criteria at both rates. Keep the default. |
| [07 - Competitive Diagnostics](07-competitive-diagnostics/ORM-Architecture-Comparison.md) | Four instrumented paths, 264,000 operations, and server-side SQL counts. | A single read reduced reservation service time, not end-to-end P99 at 1,750 ops/s. Doctrine and Eloquent also reread stock in the original harness, despite exposing APIs for combining the lock and read. |
| [08 - Multi-Database A-B Test](08-multi-database/ORM-Multi-Database-AB-Results.md) | Comparison and measurements from all four databases, including a MariaDB repeat: 38,400 operations. | Median latency improved on three servers. MariaDB P99 worsened in both runs; a warm Identity Map returned stale stock. SQLite used an explicit fallback, not a row-level lock. |
| [09 - Locking Contract](09-locking-contract/ORM-Locking-Read-Contract-Proposal.md) | Proposed contract and new proof: PostgreSQL 7/7, MySQL 7/7, MariaDB 7/7, SQLite 2/2. | Correctness proof for a flat entity. It is not a general implementation, another performance benchmark, or release approval. |
| [10 - Validated Optimizations](10-validated-optimizations/IMPLEMENTATION.md) | Four independent PRs, validation on four databases, and a [matched PostgreSQL competitor rerun](10-validated-optimizations/COMPETITOR-RERUN.md). | Merged #25–#28. The benchmark supports the observed P99 improvement at the tested point, not a universal ranking or a capacity ceiling. |
| [11 - Reservation Saturation](11-reservation-saturation/REPORT.md) | PostgreSQL rate sweep, queue and service attribution, lock-wait sampling, and a four-versus-eight worker A/B. | Hot-SKU contention saturated earlier; eight workers did not restore the SLO. No runtime or worker default changed. |

Related milestones on GitHub: [transactional closure #16](https://github.com/KaririCode-PHP/orm/pull/16), [CLI migration documentation #19](https://github.com/KaririCode-PHP/orm/pull/19), [ORM 8.1.1 release #20](https://github.com/KaririCode-PHP/orm/pull/20). None of these constitutes approval for the new locking read.

## How to resume the work

For throughput work, start with the [Study 11 result](11-reservation-saturation/REPORT.md). Test application-layer admission limits before changing ORM locks or raising default worker concurrency. The following steps apply to the separate locking-read proposal.

1. Pin a main revision, rerun the contract tests, and close the remaining cases: composite keys, lazy ghosts and readonly fields, relationships, selective rollback, and tenancy.
2. Fix the acceptance criteria before measuring. Run the official DevKit and CI database matrix, then repeat the multi-database A/B under load without averaging results across databases. For MariaDB, repeat both the normal and contended workloads with longer arms.
3. Publish negative results without changing the metric or dropping test arms. For every new round, retain the code, revision, configuration, per-arm results, checksums, protocol, and decision. Do not overwrite original measurements.

## Reproducibility and archive custody

This directory contains the public reports and selected machine-readable summaries. The full evidence bundles, including original traces and lab scripts, are retained separately and are **not included in this repository**. See [Evidence-Inventory.tsv](Evidence-Inventory.tsv) for bundle names, byte counts, and SHA-256 digests. An inventory entry is not a download link.

The [benchmark pull request](https://github.com/KaririCode-PHP/orm/pull/21) contains the comparative harness pinned in the capacity report. See the repository [benchmark guide](../../benchmarks/README.md) for the SQLite comparison and interoperability checks already in main. The locking study is a proposal, not a supported API or a change to the ORM.

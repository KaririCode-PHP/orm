# KaririCode ORM · Study 10 implementation review

19 December 2026 · Four independent commits on [e0dc6c1](https://github.com/KaririCode-PHP/orm/commit/e0dc6c1afea3ad099f088e37e5ba2949671c07ba)

The four primary workloads improved against the baseline on every engine. The lookahead fix also removes a reproducible hidden write. The direct prototype comparisons establish clear gains for large DTO lists and show some residual uncertainty for polymorphic loads. Timing results do not establish equivalence or an application capacity increase.

## Delivery and checks

| PR | Single commit | Files | Diff | SQLite + PostgreSQL + MySQL | SQLite + PostgreSQL + MariaDB | Hosted CI |
|---|---|---:|---:|---:|---:|---|
| [#25](https://github.com/KaririCode-PHP/orm/pull/25) | [c21b6c2](https://github.com/KaririCode-PHP/orm/commit/c21b6c2d959829cf4e51d8e50f455e92fbd41f92) | 7 | +163 / −6 | 660 / 9938 | 660 / 9942 | [success](https://github.com/KaririCode-PHP/orm/actions/runs/50508049095) |
| [#26](https://github.com/KaririCode-PHP/orm/pull/26) | [328460b](https://github.com/KaririCode-PHP/orm/commit/328460b37f39c91e6b6252d7517efe7683ddf992) | 4 | +100 / −28 | 651 / 9875 | 651 / 9879 | [success](https://github.com/KaririCode-PHP/orm/actions/runs/50508495674) |
| [#27](https://github.com/KaririCode-PHP/orm/pull/27) | [6f60f11](https://github.com/KaririCode-PHP/orm/commit/6f60f1165c74bb6096790adfb3ced1e686eee798) | 3 | +180 / −57 | 653 / 9879 | 653 / 9883 | [success](https://github.com/KaririCode-PHP/orm/actions/runs/50509297811) |
| [#28](https://github.com/KaririCode-PHP/orm/pull/28) | [6aa808b](https://github.com/KaririCode-PHP/orm/commit/6aa808bc461aec4757f1724c42f036e6575a52ca) | 3 | +152 / −6 | 653 / 9881 | 653 / 9885 | [success](https://github.com/KaririCode-PHP/orm/actions/runs/50508784348) |
| Combined locally | Four diffs | 17 | +595 / −97 | 670 / 9984 | 670 / 9988 | Local only |

Each PHPUnit cell shows tests / assertions for one complete run. Both configurations fail on skipped tests. Some fixtures are SQLite-specific. These totals cannot be attributed separately to each engine. PHP 8.4.27, PHPUnit 11.5.56 and DevKit 1.9.2 ran against SQLite, PostgreSQL 17.12, MySQL 8.4.13 and MariaDB 11.8.9. PostgreSQL used a separate application role. The local workspace reconstructed the baseline from source files. All 17 changed GitHub blob hashes were checked against the tested files.

PHPStan max, Psalm 1, PHP-CS-Fixer, complexity, spec check and performance audit passed on the four individual trees and the combined tree. The existing 15 complexity allowances and soft warnings remain. Neither tools/complexity-baseline.json nor infection.json5 changed. Hosted CI runs composer check including Infection with an 80% minimum MSI and covered MSI. No local full mutation run or exact mutation score is claimed. The four PRs were merged separately, in order #25 to #28. The final integration commit is [8a9a401](https://github.com/KaririCode-PHP/orm/commit/8a9a40138d8dbd60131257d5846f47648d4407fd), and its [post-merge CI passed](https://github.com/KaririCode-PHP/orm/actions/runs/50511095455). The integrated Git tree matched the exact candidate tree used in the separate [competitor rerun](COMPETITOR-RERUN.md). The test counts above are from the local validation, not CI totals.

### #25 · Stop before hydrating the lookahead row

The repository computes hasMore on raw rows, removes only the extra row and passes the visible objects to the shared internal CursorPage factory. The cursor still comes from the final visible object. Page sizes below one now raise InvalidChunkSizeException before SQL. PHP_INT_MAX avoids arithmetic overflow. The changelog records the lifecycle change. ReadModelQuery::get() is untouched.

Across all four databases, the synthetic callback changed row 21 on baseline flush inside the transaction. Both #25 and the combined tree had zero pending updates and row 21 stayed at zero. Rollback restored zero in every arm. With 20 items and 1,000 children only on the hidden owner, owner callbacks fell from 21 to 20 and child callbacks from 1,000 to zero. Both paths issued two reads. Page two returned owner 21 and all children. Additional tests cover empty and exact pages, invalid sizes, custom keys, identity reuse, lazy ghosts, STI and callback failure.

### #26 · Compile DTO constructor descriptors

One plan per hydrator and DTO class keeps names, snake-case keys, reflection parameters and named types. It builds one argument array per row. Tests cover null and missing keys, simultaneous aliases, dates, unions, no-argument construction, fresh object defaults and release of row values. findAllAs() retains its distinct precedence and defaults.

### #27 · Reuse managed hydration and extraction descriptors

The WeakMap is keyed by metadata identity. Absent property mappings fail only when accessed. Descriptors preserve column order and virtual flags. The registry is queried on each use, with a single lookup on a hit and lazy enum registration on a miss. Unknown types still fail. Tests check replacement, enum reads and writes, missing properties, partial rows, raw hooks, uninitialized fields and weak references. Existing embedded, inheritance, rollback and lifecycle tests run in the suite. The constructor path remains separate.

The initial PR revision lost 4–6% on three managed-page comparisons against the study prototype. The final revision uses the WeakMap directly in the loops, reuses the virtual flag and avoids checking the registry twice on hits. The final 18-block campaign below supersedes the early managed measurements. Earlier results remain in the archive.

### #28 · Accumulate polymorphic keys locally

A private void helper mutates only the loader call’s local array by reference. It preserves scalar eligibility, key normalization, target deduplication and one query per eligible type. Tests exercise missing and unknown aliases, mixed string/integer keys including leading zeroes, repeated targets, tenant filtering and rejection of mixed scopes. A PDO test double models a 999-bind ceiling on SQLite, including the tenant binding. Overflow must fail closed and roll back. Real four-engine trials separately exercised 4,000 distinct keys. Native hard limits were not exhaustively probed. No new chunking policy was introduced.

## Independent measurement against main and Study 10

Each line compares identical public operations. The main and PR columns are arm medians in milliseconds. Δ is the median of paired time changes, with a 95% percentile bootstrap interval in percentage points. Negative is faster. The historical column is the original prototype versus its own baseline. The final column compares the PR directly to that prototype in a separate paired campaign. The two comparisons use different samples.

| Workload | Engine | Main → PR, ms | Δ vs main [95%] | Study 10 Δ | PR vs prototype [95%] |
|---|---|---:|---:|---:|---:|
| #25 · 1,000 hidden children | PostgreSQL | 4.687 → 0.463 | -90.16% [-90.31, -86.59] | -89.68% | -1.33% [-8.18, 4.9] |
| #25 · 1,000 hidden children | MySQL | 4.841 → 0.786 | -84.08% [-85.27, -83.35] | -87.14% | +0.00% [-7.92, 5.7] |
| #25 · 1,000 hidden children | MariaDB | 4.654 → 0.668 | -85.91% [-87.17, -84.59] | -89.03% | -1.39% [-4.13, 0.86] |
| #25 · 1,000 hidden children | SQLite | 4.133 → 0.190 | -95.41% [-95.68, -94.93] | -95.33% | +0.77% [-3.51, 4.05] |
| #26 · 1,000 DTOs | PostgreSQL | 5.101 → 2.618 | -49.10% [-56.23, -38.36] | -49.52% | -8.60% [-12.79, -0.8] |
| #26 · 1,000 DTOs | MySQL | 4.645 → 2.032 | -56.80% [-61.29, -52.93] | -50.51% | -5.49% [-10.74, -2.83] |
| #26 · 1,000 DTOs | MariaDB | 4.537 → 1.895 | -58.47% [-64.48, -56.73] | -49.94% | -10.19% [-17.53, -8.19] |
| #26 · 1,000 DTOs | SQLite | 4.264 → 1.649 | -61.60% [-62.15, -60.14] | -55.85% | -15.12% [-19.18, -11.74] |
| #27 · 1,000 managed | PostgreSQL | 5.792 → 4.367 | -26.79% [-28.53, -24.81] | -21.50% | -3.04% [-6.11, -1.76] |
| #27 · 1,000 managed | MySQL | 5.762 → 4.442 | -23.96% [-25.62, -19.41] | -18.94% | -1.78% [-3.98, 1.41] |
| #27 · 1,000 managed | MariaDB | 5.391 → 4.152 | -24.45% [-26.0, -20.94] | -19.83% | -3.65% [-6.09, -0.51] |
| #27 · 1,000 managed | SQLite | 4.953 → 3.670 | -25.55% [-26.7, -24.52] | -25.19% | -0.23% [-2.18, 2.5] |
| #27 · clean flush | PostgreSQL | 2.961 → 2.273 | -23.45% [-25.28, -21.9] | -20.60% | -6.42% [-9.18, -3.35] |
| #27 · clean flush | MySQL | 2.975 → 2.309 | -21.81% [-23.39, -20.15] | -17.56% | -4.18% [-6.22, -2.04] |
| #27 · clean flush | MariaDB | 2.921 → 2.286 | -22.13% [-23.62, -19.99] | -20.97% | -3.87% [-5.89, -1.65] |
| #27 · clean flush | SQLite | 2.951 → 2.317 | -21.57% [-22.72, -19.97] | -20.41% | -1.57% [-4.81, 1.53] |
| #28 · 4,000 distinct keys | PostgreSQL | 42.358 → 34.207 | -18.90% [-21.4, -17.11] | -19.74% | -0.67% [-6.76, 5.51] |
| #28 · 4,000 distinct keys | MySQL | 65.352 → 56.055 | -12.65% [-15.71, -11.19] | -9.83% | +2.25% [-2.34, 4.8] |
| #28 · 4,000 distinct keys | MariaDB | 67.852 → 56.726 | -15.98% [-19.9, -11.26] | -15.46% | +2.43% [-0.46, 6.26] |
| #28 · 4,000 distinct keys | SQLite | 92.317 → 84.057 | -8.60% [-9.09, -6.63] | -9.04% | -0.76% [-3.91, 5.55] |

All 16 primary PR/engine intervals versus main are below zero, as are the four clean flush intervals. None of the primary PR-versus-prototype intervals is wholly above zero. This does not rule out small regressions. For 4,000 targets the MySQL and MariaDB point estimates were 2.25% and 2.43% slower than the prototype. No non-inferiority margin was specified.

### Small workloads and repeatability

The first MariaDB run at 25 keys gave +10.38% [0.87, 23.55] versus main. The initial SQLite comparison against the prototype also showed a slowdown. A separate balanced run increased each process from three to 31 measured loads with the same #28 code. Both runs are retained. Small sizes remain sensitive to SQL latency.

| Engine | No hidden children | One DTO | 25 keys, initial | 25 keys, repeat | Repeat vs prototype |
|---|---:|---:|---:|---:|---:|
| PostgreSQL | +12.74% [-15.55, 34.13] | -2.14% [-33.65, 11.09] | +7.04% [-2.33, 21.53] | -1.80% [-3.96, 1.62] | +0.79% [-8.31, 3.82] |
| MySQL | -0.42% [-11.72, 1.44] | -22.05% [-32.27, -6.34] | -4.61% [-16.66, 3.65] | +1.54% [-0.05, 8.74] | +0.81% [-2.64, 4.71] |
| MariaDB | +1.02% [-9.45, 35.75] | +27.17% [-6.05, 45.23] | +10.38% [0.87, 23.55] | +1.69% [-1.94, 15.72] | +0.68% [-1.81, 3.74] |
| SQLite | +0.02% [-11.58, 8.66] | -25.26% [-29.07, -23.18] | -4.89% [-7.48, -2.28] | -2.48% [-5.76, -0.96] | +0.44% [-2.84, 1.92] |

### Worker cost

Twelve fresh CLI processes per arm ran the six-field DTO probe. With classes loaded, the first hydration on a fresh hydrator took 3.621 → 3.285 µs (paired −9.12%, 1,001 observations per process). The first call before warming took 203.05 → 202.61 µs (paired +0.23%). The timer excludes instantiating the hydrator. Neither figure measures full application startup.

For one DTO class the live PHP heap delta rose from 1,168 to 6,392 bytes, an additional 5,224 bytes. Another 100,000 DTOs added zero retained bytes after warm-up. In #27, 10,000 newly read metadata keys and their entities were released, with zero additional retained bytes after warm-up. Every process checked weak references. These measurements use memory_get_usage(false) with collection in a reused CLI process. They do not measure RSS or actual FrankenPHP, RoadRunner or Swoole deployments. The DTO cache grows with distinct classes used by a hydrator.

## Combined local validation

The exact diffs were applied together on a disposable tree. This separate run measures interactions. Individual percentages cannot be added. Each cell shows main → combined median milliseconds and paired Δ.

| Workload | PostgreSQL | MySQL | MariaDB | SQLite |
|---|---:|---:|---:|---:|
| 1,000 hidden children | 4.558 → 0.498 (-88.49%) | 4.587 → 0.621 (-85.65%) | 4.322 → 0.429 (-90.02%) | 3.986 → 0.164 (-95.85%) |
| 1,000 DTOs | 4.578 → 2.120 (-53.54%) | 4.629 → 2.001 (-56.56%) | 4.412 → 1.969 (-55.28%) | 4.313 → 1.686 (-61.16%) |
| 1,000 managed | 5.639 → 4.386 (-21.00%) | 5.351 → 4.049 (-24.24%) | 5.338 → 4.045 (-25.72%) | 4.849 → 3.616 (-25.78%) |
| clean flush | 2.888 → 2.379 (-19.75%) | 2.879 → 2.217 (-22.60%) | 2.938 → 2.228 (-23.49%) | 2.895 → 2.239 (-22.39%) |
| 4,000 distinct keys | 43.031 → 30.054 (-32.05%) | 65.331 → 52.580 (-19.86%) | 65.616 → 52.740 (-18.37%) | 92.469 → 81.414 (-12.49%) |

## Method and limitations

Benchmarks used PHP CLI 8.4.28, OPcache on, JIT off and CPU affinity on logical CPU 3. Each database used disposable local fixtures. The two-arm runs alternate order across 12 pairs. The final managed campaign and small-key follow-up balance all six orderings of main, prototype and PR over 18 blocks. Each process warms its workload and returns the within-process median. Bootstrap intervals use 10,000 resamples of paired percentage changes and are exploratory, without a multiple-comparison adjustment. Separate arm medians need not produce the median paired percentage. The first benchmarks overlapped some local static checks.

The synthetic hidden graph is deliberately skewed. The tests verify result hashes, identity, snapshots, cursors, SQL counts where applicable and transaction boundaries. No reservation capacity, contention, P99 or production throughput claim follows. Outbox, locking, retries, savepoint and tenancy implementations are unchanged. The evidence archive includes the raw results, scripts, sanitized checks, commit identifiers and reproduction notes.

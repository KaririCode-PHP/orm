# PostgreSQL ORM comparison: inventory and reservations

KaririCode ORM, Doctrine ORM, Eloquent, and a PDO control execute the same
tenant-scoped contract. This is an **application persistence benchmark**, not
a comparison of entire PHP frameworks and not a TPC-C result. The SQLite
benchmark at [the parent directory](../README.md) remains the local microbench
for hydration, writes and lookup/reset. A fixed-SQL control and an idiomatic
managed-entity workload are separate measurements; do not equate PDO with a
full ORM.

## Reproduce

Use PHP CLI 8.4+ with PDO_PGSQL and Composer, and a **disposable** PostgreSQL
database named `orm_bench` or `orm_bench_*`. Keep both Composer locks committed.
The workload only creates and removes random `ob_…` schemas in that database.
Do not point this benchmark at a production connection. Use a schema-owner
role for fixtures and a separate login role with no superuser or BYPASSRLS
privileges for the workload. For repeatable comparison, record versions,
CPU limits, memory limits, database tuning, network topology, and commit SHA.

```sh
# From the ORM root
composer install --no-plugins --no-scripts
composer install -d benchmarks/postgresql --no-plugins --no-scripts
export ORM_BENCH_REVISION="$(git rev-parse HEAD)"
```

Set `ORM_BENCH_HOST` (default 127.0.0.1), `ORM_BENCH_PORT` (default 5432),
`ORM_BENCH_DB` (default orm_bench), `ORM_BENCH_OWNER_USER`,
`ORM_BENCH_APP_USER`, and the corresponding `_PASSWORD` environment
variables. A fresh isolated database with no unrelated clients is recommended.

```sh
mkdir -p /tmp/orm-pg-evidence
php -dopcache.enable_cli=1 -dopcache.jit=disable benchmarks/postgresql/run.php smoke \
  > /tmp/orm-pg-evidence/smoke.jsonl

# rows per tenant, total intended arrivals, arrivals/s, workers, blocks, profile
php -dopcache.enable_cli=1 -dopcache.jit=disable benchmarks/postgresql/run.php \
  load 10000 400 200 2 4 uniform > /tmp/orm-pg-evidence/uniform.jsonl

php benchmarks/postgresql/summarize.php /tmp/orm-pg-evidence/uniform.jsonl 25
```

Explore one configuration per file. On a dedicated host, first calibrate the
runner at sub-saturation rates; then sweep rates separately for `uniform`
and `hot`. An example candidate for a comparative campaign is 50,000 rows per
tenant, 60-second samples and at least 24 matched blocks per rate, with the
same provisioned workers for every arm. Use pilot variation to choose a final
budget. Record the SLO before viewing outcomes; 25 ms is an illustrative
argument, not a KaririCode Spec threshold. Report the highest offered rate
that meets the same SLO and no error/drop conditions in all matched blocks,
not the highest rate that merely finishes. Do not claim capacity from a
single rate.

## Recorded results and scope

The [capacity report](../../docs/performance-studies/02-competitive-capacity/ORM-Capacity-Report.md) records the follow-up on PostgreSQL 17.12. All three ORMs passed the registered criteria at 1,750 offered operations per second; none passed every arm at 2,000. At the shared passing rate, Doctrine had the lowest median P99. This is a result for this fixture, workload, operating point and run length, not a universal ranking.

See the [study index](../../docs/performance-studies/README.md) for the frozen source revisions and the separate multi-database A/B study. The PostgreSQL runner does not establish comparative capacity on MySQL, MariaDB or SQLite.

## Contract and controls

- **Catalog:** keyset page of 20 items, tenant-scoped, ordered by stock id.
  Each ORM hydrates the 21-row overfetch into models/entities, then
  returns the same normalized representation. PDO returns associative rows
  using a reference SQL statement rather than tracking entities.
- **Reserve:** check request identity and current stock, mutate stock, save
  the reservation, insert a matching outbox row, and commit. Replay is safe;
  a changed payload/key pairing is a conflict. All variants use the same
  PostgreSQL advisory lock for duplicate keys, row lock for stock, tenant
  predicate/policy, and SQL for reading idempotency history/writing the
  outbox. The ORM-specific paths perform stock lookup/change and reservation
  persistence; PDO implements those with explicit SQL. The PostgreSQL RLS
  policy is part of this application fixture, not a test of the ORM's
  tenant adapter. No external payment provider or relay is timed.
- **Forced rollback:** fail after issued writes and outbox INSERT, not
  before SQL. Each arm reconciles stock and confirms every reservation has
  one corresponding event; there is no exactly-once publication claim.
- The smoke check verifies missing tenant, cross-tenant access, replay,
  payload conflict, independently reused tenant-local request key, forced
  rollback, lack of oversell, and catalog ordering. Load validates page
  sequences, accounts for every arrival, and independently reconciles
  stock changes by tenant and item.
- Same dataset shape/config, fresh schema per arm, rotated and reversed arm
  order. All adapters see the shared durable PostgreSQL settings and explicit
  transaction scopes. KaririCode/Doctrine clear identity state between
  requests; Eloquent does not supply a corresponding identity map. Eloquent
  and Doctrine run in separate processes during timed arms.
- The PHP driver dispatches a deterministic open-loop trace to fixed
  workers by round-robin slot, rather than interarrival time depending on
  completion. The trace approximates 70% catalog, 25% reserve, 5% forced
  rollback. `hot` deliberately drives more reservations to four shared SKU
  positions per tenant and may exhaust them. Inspect the mix and status
  counts: “out of stock” is a valid business decision cheaper than a
  committed reservation, so hot and uniform are never pooled.
- The times include client-side queuing from intended arrival, service,
  transaction commit, and encoding. Transport is local CLI/TCP to
  PostgreSQL: there is no HTTP, no remotely calibrated generator, and no
  claim about production SAPI. Round-robin static dispatch is not a
  central load balancer and can cause per-worker queues. Report queue P99
  and service P99 separately. Arrivals beyond the bounded drain window are
  counted as dropped; report errors/drops independently from percentiles.
  A service timeout is an error, not another successful completion.
- PHP heap peak is not RSS. Queries/statement counts and PostgreSQL
  `pg_stat_statements`/EXPLAIN sampling belong in a separate diagnostic pass,
  not a timed variant.
- Each JSONL arm contains raw observations, outcomes, no user data, and
  a fixture reconciliation. The summarizer reports medians of run-level
  percentiles, with paired changes of P99. It withholds the bootstrap
  interval below 12 complete matched blocks. This is not a minimum sample
  rule for certification: choose repetitions by variance and practical
  precision, not just a fixed number. Interpret 25 ms as a predeclared SLO
  for the particular fixture where it is used.

## Sources

- [Kalibera & Jones: Rigorous Benchmarking in Reasonable Time](https://kar.kent.ac.uk/33611/)
- [Schroeder et al.: Open Versus Closed: A Cautionary Tale](https://www.usenix.org/conference/nsdi-06/open-versus-closed-cautionary-tale)
- [Difallah et al.: OLTP-Bench](https://www.cs.cmu.edu/~pavlo/static/papers/oltpbench-vldb.pdf)
- [Yang et al.: ORM performance antipatterns in practice](https://doi.org/10.1145/3180155.3180194)

## Diagnostic lanes

```sh
# No database I/O in the measured interval. Run each in a fresh process.
php -dopcache.enable_cli=1 benchmarks/postgresql/run.php map kariri 10000
php -dopcache.enable_cli=1 benchmarks/postgresql/run.php map doctrine 10000
php -dopcache.enable_cli=1 benchmarks/postgresql/run.php map eloquent 10000

# Identical SQL and result checks with each adapter's driver API.
# Uses the same load argument layout; only rows and blocks affect this lane.
php -dopcache.enable_cli=1 benchmarks/postgresql/run.php sql 10000 400 200 2 4 uniform \
  > /tmp/orm-pg-evidence/fixed-sql.jsonl
```

The mapping diagnostic starts from the same decoded rows. KaririCode
constructs objects with its hydrator, Doctrine materializes and tracks via
its version-pinned UnitOfWork entry point, and Eloquent builds models from
rows. Tracking is not equivalent across them; this is attribution, not a
managed entity ranking. The fixed SQL lane measures execute+fetch, without
hydration, with the same schema/transaction policy and typed binds. It runs
one untimed warm query per arm; final consumption is checked after timing.
Treat differences as driver/interface clues. Run the managed workload
separately for application comparisons.

# Data Mapper comparison
For the three-ORM inventory and reservations workload, see the
[PostgreSQL comparison](postgresql/README.md).

Run from the repository root with PHP 8.4+, pdo_sqlite, OPcache, Composer 2 and Python 3. The root dev autoloader supplies the same connection and session factory as the integration tests. Doctrine and the optional ecosystem packages have independent locks outside the runtime dependency graph.

```sh
composer install --no-plugins --no-scripts
composer install -d benchmarks --no-plugins --no-scripts
python3 benchmarks/compare.py 7 > /tmp/orm-comparison.json
composer install -d benchmarks/interop --no-plugins --no-scripts
php benchmarks/interop/check.php
```

## Local reference

[All 70 observations](results-sqlite.json) on PHP 8.4.27, SQLite 3.46.1 in memory, Doctrine ORM 3.8.0 and DBAL 4.6.0. Each cell shows the median of seven independent processes. Each round rotates the starting task. OPcache CLI was enabled and JIT and PCOV were disabled. Timing uses hrtime. Schema creation, seed data and construction of write objects precede timing. Hydration and worker lanes include 100 warm-up lookups before measurement.

| Task | PDO | KaririCode | Doctrine |
| --- | ---: | ---: | ---: |
| Read and hydrate 10,000 readonly records | 4.85 ms | 42.62 ms | 38.05 ms |
| Persist and flush 1,000 assigned IDs | 0.76 ms | 5.81 ms | 16.30 ms |
| 10,000 lookup and reset cycles | 36.92 ms | 140.48 ms | 176.77 ms |
| PHP live bytes retained after those cycles | 0 | 0 | 0 |

Both ORMs use the same [record](Record.php) with a public constructor and three fields. The read includes SQL, materialization and identity registration in both ORMs. PDO constructs objects manually without tracking. The KaririCode session uses the opt-in constructor and automatic multi-row inserts. PDO reuses one statement in a transaction. The separate bulk path skips managed state and takes 2.66 ms per 1,000 rows. Each lane verifies quantities and read/write counts or the worker checksum.

The worker case reads one record per cycle with a reused connection and clears managed state. The harness samples live PHP memory every 1,000 cycles after cycle collection. The JSON reports peak and net bytes above the warmed baseline. This does not measure RSS, native driver buffers, network latency, contention or a real HTTP worker. Test the production driver, entity graph and process lifetime before extrapolating.

The optional [integration probe](interop/check.php) resolves two tenants through kariricode/tenancy and takes an exclusive SQLite PDO handle from kariricode/database. The ORM manages transaction boundaries. This bypasses DBAL execution middleware.

## Two-process deadlock drill

Use disposable databases only. Both commands need PHP CLI with pcntl, PDO drivers, the integration suite environment variables and permission to create and drop a randomly named table. Set ORM_TEST_PGSQL_DSN, ORM_TEST_PGSQL_USER and ORM_TEST_PGSQL_PASSWORD for PostgreSQL. Use the ORM_TEST_MYSQL_ prefix for MariaDB or MySQL. Enable InnoDB deadlock detection.

```sh
php benchmarks/deadlock.php pgsql
php benchmarks/deadlock.php mysql
```

Each child opens a fresh connection, updates a different row, waits for its peer, then updates the other row. The script fails unless exactly one transaction is replayed, both increments are durable on each row and an independent observer can acquire the advisory locks after commit. Local runs passed on PostgreSQL 17.12, MySQL Community 8.4.13 and MariaDB 11.8.9.

## Performance studies and decisions

See the [study index](../docs/performance-studies/README.md) for the comparative capacity run, paired A/B results, and the proposed locking-read contract. The reports distinguish measured improvements from experiments that did not meet their acceptance criteria.

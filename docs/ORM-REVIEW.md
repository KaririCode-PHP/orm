# Persistence review and upgrade guide

## Findings at a0280e4

1. Tenant resolution could occur after an identity hit. Relation paths, direct writes and a reused session needed the same boundary as repository reads. An unresolved request or a stale object could reach another tenant's state.
2. Dependency ordering and version guards covered only some operations. Cycles, parent-first removal and conflicting deletes needed explicit outcomes. Per-row INSERTs also multiplied driver calls for simple records.
3. The outbox already participated in flush. It lacked a concurrent consumer contract with a bounded failure path. A successful publish followed by a lost acknowledgement can deliver an event twice.

The baseline passed [the upstream pipeline](https://github.com/KaririCode-PHP/orm/actions/runs/50419444469) and 574 local tests with 5,062 assertions. These findings concern paths outside that original coverage.

## Delivery plan and verification

| Priority | Change | Evidence |
| --- | --- | --- |
| P0 | Require scope before identity lookup, bind scope to writes and relations, deny unsafe bulk operations and constrain query operators | WhereTenantIsolationTestCase, PostgreSqlRowLevelSecurityTest, QueryBuilderSqlTest |
| P0 | Require the expected version on removal and restore, clear failed work and abort conflicting graphs | FlushLifecycleTest and the optimistic locking and cascade suites |
| P1 | Order mapped object dependencies, lock by identity and replay explicitly aborted transactions | AdvisoryLockTestCase with independent database sessions |
| P1 | Deliver due outbox entries under indexed row locks, schedule retries and retain dead events | Two consumers, a failing publisher and rollback tests |
| P1 | Bound detached scans and writes, clear worker state and expose repeated query signals | BulkOperatorSqliteTest and 500 alternating requests per WHERE isolation fixture |
| P2 | Compile mappings, enable explicit promoted properties and constructor hydration and preview pending migrations | MetadataCompilerTest and MigrationCommandsTest |
| P2 | Compare the same data in three persistence stacks and exercise optional ecosystem packages | [Commands and samples](../benchmarks/README.md) |

## Request boundaries

Use a separate session, connection and context for every concurrent coroutine or fiber. A sequential worker may reuse the session after cleanup. Resolve the tenant from authenticated application state. The concrete Session method `forTenant($resolve, $operation)` takes a resolver returning a string or null and calls the operation with the session. It requires a clean boundary and resets on exit, including exceptions. Finish generators inside that boundary.

For manual middleware use `setTenant()` before scoped work and `resetForRequest()` in finally. The latter rolls back open transaction levels, drops managed objects, resets telemetry and releases tenant and repository state. Between batches `clear()` discards pending work and keeps the current tenant. Flush first if the batch should be saved. Never share an active PDO transaction with another owner. The [optional integration check](../benchmarks/interop/check.php) uses TenantRegistry and a dedicated PDO handle from ConnectionRegistry.

Map `tenant_id` as a string on scoped tables. Include it in scoped joins and pivot tables and supply the matching value at insert. Existing applications relying solely on RLS must migrate their mapping. Use tenant-aware unique and foreign keys where IDs are local. Install PostgreSQL policies for reads and writes under a role without RLS bypass or table ownership. The ORM calls `set_config('app.current_tenant', ..., true)` in the transaction and adds a bound predicate. SQLite and MySQL use predicates. A scoped repository rejects custom raw queries. Treat read models, SQL fragments, identifiers, mappings and direct DB calls as trusted application code. Map approved request fields through a DTO before constructing entities.

## Mapping and workers

The default mapper retains explicit attributes and raw property access. Use `#[MapPromoted]` to infer public promoted readonly columns, keep `#[Id]` explicit and override individual columns with `#[Column]`. See the [record fixture](../benchmarks/Record.php). Enabling `throughConstructor: true` invokes application code on every load. Use a pure public constructor on a final readonly class with assigned identity and fully mapped promoted public properties. Relations, embedded objects and optimistic version fields require the general mapper.

Warm a MetadataRegistry with the trusted class list using `warmUp($classes)`. During the build write `(new MetadataCompiler())->compile($registry)` to a release-specific PHP file and load it with `MetadataRegistry::compiled(require $path)`. Deploy the file atomically with the matching code and recycle workers on release. Missing classes fail closed. This removes attribute discovery on that path. Private property access, native lazy objects, embedded mapping and lifecycle callbacks may still use reflection.

Use embedded objects for value types and backed enums for constrained scalar values. The `uuid_strict` converter checks canonical hyphenation. The historical `uuid` mapping accepts existing strings. Dates use UTC on storage and hydrate to DateTimeImmutable. JSON arrays need a domain converter for application-specific shapes.

## Writes and concurrency

Flush orders referenced objects before dependants for insert and update, then removes dependants first. Only mapped object dependencies are visible. Test scalar-only foreign keys, unique swaps and deferred constraints separately. Cycles among inserts raise CyclicDependencyException. Rows that exist may refer to each other, so updates do not, and the database decides whether the rows of a cycle can be removed. Resolve OptimisticLockException by reloading and reconciling the conflict. The concrete repository method `lock($id, skipLocked: true)` requires a transaction and returns false for absent or skipped rows. Acquire it before reading state. It does not refresh an existing instance. SQLite rejects row locking.

Use `retryTransaction($operation, attempts: 3)` only for idempotent work starting from an empty session. Read fresh state in each attempt. SQLSTATE 40001 and 40P01 qualify for bounded jittered retry. Commit uncertainty and optimistic conflicts require application reconciliation. The suite injects abort codes through the server. A separate [two-process drill](../benchmarks/README.md#two-process-deadlock-drill) forces a real deadlock, verifies the retry and checks both durable state and lock release.

The Unit of Work groups homogeneous constructor-mapped inserts with assigned IDs where eligible. For imports, `BulkOperator::insertBatches()` consumes an iterable inside one transaction. Bulk writes bypass managed lifecycle callbacks. Keep aggregates, scoped entities and versioned rows on the managed path. Use `scan(size: 500)` for detached keyset reads with one simple stable primary key. It omits lifecycle hooks and relation loading. Separate pages can see concurrent commits. Use eager mappings or `loadRelations()` on managed batches for related objects.

## Outbox rollout

Ensure the existing orm_outbox has a unique, indexable event_id and event_type, payload and occurred_at columns. Apply this change in a versioned migration before starting the optional relay on PostgreSQL or InnoDB with SKIP LOCKED support.

```sql
ALTER TABLE orm_outbox
    ADD COLUMN delivery_state VARCHAR(16) NOT NULL DEFAULT 'pending',
    ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN available_at BIGINT NOT NULL DEFAULT 0;
CREATE INDEX orm_outbox_due
    ON orm_outbox (delivery_state, available_at, occurred_at, event_id);
```

Backfill historical acknowledgements before enabling polling, since the default makes existing rows eligible. Use a dedicated connection resolving the same table as the writer. Keep the index name on MySQL and MariaDB. The relay uses it to avoid a filesort that can lock all candidates.

Call `OutboxRelay::poll($publish)` with a closure accepting event ID, type and JSON. The publisher must enforce a timeout and deduplicate by ID. A normal return acknowledges the event. An Exception or an Error schedules an exponential delay starting at one second and capped at one hour, and the default eighth failure marks the event dead; an Error is thrown again after that commit. The due time is UTC Unix seconds. A database failure rolls back, and the event stays pending. Monitor idle, published, retry and dead outcomes. Audit and requeue dead rows explicitly after resolving the cause. Delivery is at least once. Stop consumers before a rollback and preserve delivery state for reconciliation.

## Schema and telemetry

Run `php bin/console migrate --dry-run` to list pending versions without creating the history table or executing migration bodies. It does not render SQL. Review `SchemaComparator::diff($classes)` for supported column and index differences. Use versioned up and down steps and exercise `migrate:rollback` on a disposable database. Run MySQL and MariaDB migrations outside application transactions. The executor rejects a nested run. MySQL DDL can implicitly commit. With the built-in PDO connection, the executor opens a fresh transaction for the migration history after an implicit commit. A crash between DDL and recording the migration still requires manual reconciliation. Back up data before destructive changes.

For sequence IDs, PostgreSQL and MariaDB support native sequences. On Oracle MySQL and SQLite use assigned IDs or auto-increment. A request for an unassigned sequence ID on an unsupported server fails with SequenceNotSupportedException before allocation.

## Local validation

Both runs used PHP 8.4.27 with SQLite 3.46.1 and PostgreSQL 17.12. The optional PDO MySQL endpoint was changed between runs. The command was `kcode test --fail-on-skipped`.

| Additional server | Tests | Assertions | Failures or skips |
| --- | ---: | ---: | ---: |
| MariaDB 11.8.9 | 618 | 9,392 | 0 |
| MySQL Community 8.4.13 | 618 | 9,388 | 0 |

The different assertion counts reflect positive native sequence tests on MariaDB and typed refusal on MySQL. The two-process deadlock drill also passed on each of the three servers. The benchmark directory includes separate instructions for the optional integration probe and concurrency drill.

Bind one request-scoped OrmTelemetry instance to the provider or pass it as QueryLogger and to IdentityMap. Its callback receives an operation and milliseconds. Translate these into histograms and completed spans in the application exporter. A custom QueryLogger takes precedence. Signals cover completed statements, flush, identity and second-level lookup hits and misses. In development set repeatThreshold to 5 for one warning per repeated parameterized SELECT shape per request. Tracking is bounded to 256 fingerprints. The callback receives no SQL or bindings.

## Remaining validation

Run sustained load tests under FrankenPHP, RoadRunner and Swoole with concurrent requests. Profile hydration with representative relation graphs. Add failure spans and validate the application observability adapter against a collector. Repeat schema and recovery drills on the target database versions before production rollout.

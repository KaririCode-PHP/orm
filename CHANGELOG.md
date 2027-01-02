# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Security

- `ReadModelQuery` puts each condition of `where()` and `orWhere()` in parentheses,
  as the query builder of the repositories does. A condition with an `OR` of its own
  left the others: `where('tenant_id = :t')` with `where('a OR b')` returned the rows
  of other tenants in which `b` held, in `get()`, `first()` and `count()`. Queries that relied on the
  missing parentheses to join parts of a condition no longer work. The keys of `withCache()` change,
  so its entries are read once more.

### Added

- `EntityFileNotWrittenException` (5355) and `MigrationFileNotWrittenException` (5299).
- `MigrationRepository::lastApplied()`, the version that a rollback reverts.

### Changed

- **`or()` with a specification without a condition selects every row.** Such a specification is satisfied by
  every entity, but `OrSpecification` dropped its side from the SQL and selected only the rows of the other
  one. A list that combines optional filters with `or()` shows more rows after the upgrade when one of them is
  not set: leave such a filter out of the `or()` if it must not open the list.
- **`persist()`, `save()` and `restore()` take back a `remove()` or `forceDelete()` that is not flushed**, and
  the removals that only its cascade scheduled. With `save()` the flush updated the row and then deleted it;
  `persist()` failed with a duplicate key. An application that called them after `remove()` and relied on the
  removal must call `remove()` last. `persist()` of an entity that was read or flushed inserts nothing.
- **`ReadModelQuery::count()` counts the rows that `get()` reads** when the query has `groupBy()`, `having()`
  or a `DISTINCT` select. It returned the size of the first group, and `having()` with an alias of the select
  failed.
- **A `belongs_to` set to null clears its foreign key**; it was ignored. If your code sets a reference to null
  for another reason, such as to serialize the entity, do it on an entity that will not be flushed. When the
  property of the key does not take null, the flush fails with a `TypeError`.
- Rows that refer to each other, or a row that refers to itself, can be updated or removed in one flush.
  `CyclicDependencyException` is for inserts. Whether such rows can be deleted, the foreign keys of the database
  decide.
- **`cursorPaginate()` of a read model refuses a cursor when an expression, or the alias of one, comes before a
  column in the `ORDER BY`** (`CursorRequiresOrderByException`, 5223). The pages followed the column and the rows
  the expression, so some came twice and others never. Order by a stored column.
- **Two values for one placeholder are refused** (`UnsafeQueryException`, 5332) in composed specifications and in
  `where()` and `orWhere()` of a read model. Both conditions compared with the second value, as when a
  specification class was used twice. Give each value a name of its own, such as `"min_{$this->cents}"`.
- **`restore()` refuses an entity whose row a flush deleted**, with `EntityNotFoundByIdException` (5241). It
  reported success and changed nothing, or took the deletion mark off another row that had got the same id. Call
  `persist()`, which gives the entity a new row.
- **`persist()` refuses an entity whose `readonly` id the database generates and that has its id already**, with
  `PropertyNotWritableException` (5211). The flush failed with an `Error` of PHP. Persist a new instance.
- **A flush refuses a reference that was not read before `resetForRequest()` or a failed flush** and is assigned
  after it, with `TenantBoundaryException` (5273). The assignment was ignored in silence. Load the entity again.
- **A flush refuses more entities that nobody persisted** (`NewEntityNotPersistedException`, 5347), when a
  relation that does not cascade holds one whose row was deleted, one whose generated id is still a default such
  as `0`, or any new one if its holder is found only by the flush. The key was written with the deleted id, with
  `0`, or not at all. Persist the entity or add `cascade: ['persist']` to the relation.
- **`migrate:rollback` and `MigrationExecutor::rollback()` revert the migration that was applied last.** They
  took the one with the highest version, which is another one when a migration arrives late, as after the merge
  of a branch.
- **Two migrations with the same version are refused** (`MigrationVersionTakenException`, 5297) before anything
  runs. The second ran and failed when it was recorded, and then both counted as applied. Give one of them
  another version; if its changes are in the database already, add that version to `_orm_migrations`.
- `migrate:status` reads only. It created the table `_orm_migrations`.

### Documentation

- SPEC-001 §8.5 and the README name a limit: the removal of a parent fails with `OptimisticLockException` when it holds
  a child that was never persisted and that has a version and an id of the application. Nothing tells that child from one
  whose row another writer deleted. Take it out of the parent first.

### Fixed

- An entity and the one that it refers to can be removed in either order when the reference was not read. The
  flush deleted the referenced row first, and the foreign key of the database refused that.
- A decimal that SQLite gives as a float keeps 15 digits and has no exponent: `1234567890123.45` was read as
  `1234567890123.5`, and `0.00001` as `1.0E-5`, which bcmath does not take.
- `find()` of a `#[Cacheable]` entity neither reads nor fills the entity cache inside a transaction. A row that
  the transaction had changed and then rolled back stayed in the cache and answered other requests until its
  TTL ended, and a cached row hid the changes of the transaction itself. If your application reads cacheable
  entities inside transactions, clear the cache once after the upgrade.
- An entity can be restored and edited in one flush. With `#[Version]` the flush failed with
  `OptimisticLockException`, because the restore expected the version before the update.
- `EntityGenerator` reports a failed query for the row security of a table (`QueryException`, 5221). It took
  the failure for "no row security" and wrote an entity without `rlsEnabled`, whose repository adds no tenant
  to its queries. Compare the entities generated before with `pg_class.relrowsecurity`.
- `EntityGenerator::generateEntity()` and `MigrationGenerator` throw when the directory or the file cannot be
  written. They returned the path of a file that did not exist, with only a warning of PHP.
- A column with malformed JSON throws `TypeConversionFailedException` (5212), which names the entity and the
  property, and a value that JSON cannot hold `ValueNotConvertibleException` (5215). Both were PHP's
  `JsonException`. Values of embedded objects and of entities built through their constructor are reported the
  same way.
- A nested `transactional()` that fails, and whose exception the caller handles, no longer drops the
  work around it while the outer one reports success. What is pending is flushed before the savepoint,
  so lifecycle callbacks and `preFlush` listeners run at that moment. When that flush fails, the outer
  `transactional()` fails with the same exception, even if it was caught. The entities are still detached
  after the failure: read again those you want to change.
- `persist()` of a reference that was not read yet reads its row and inserts nothing. It inserted a second row, or failed.
- A foreign key that you change stays changed when its relation was read. The reference, which had not changed,
  put the old id back in silence; so did a loaded collection of the old parent.
- **A row takes the key of a parent that the same flush inserts**, be it through a `belongs_to`, a `has_many` or
  a `has_one`. It took the key at the next flush, if there was one. Until then it kept its old parent, and was
  deleted with it under `ON DELETE CASCADE`; a polymorphic key had the new type with the old id, which is another row.
- A child goes to the parent whose collection gained it, whatever the order in which the parents were read and even
  if the collection that it left still holds it. SPEC-001 §8.4 says which side of a relation gives a key.
- A child of two parents that cascade takes the key of each; one of them was lost.
- A `belongs_to` with `ownerKey` writes that column of its target. It wrote the id, even after a mere read.
- A reference that a `preUpdate` callback changes is written by the same flush.
- A reference that was not read yet gives its id to the entity it is assigned to, without a query; the key stayed as it was.
  One that another session made is read for it.
- An entity with a `readonly` foreign key can be flushed after its relation was read: an equal value is not written again.
- A soft delete that cascades to children with a version no longer makes the next flush fail with an
  `OptimisticLockException`, nor does a change to a child in the same flush. A child removed on its own in
  that flush is written once.
- **An entity that was removed stays removed.** While a relation that cascades persist still held it, be it the
  collection of its parent, a `has_one` or a `belongs_to`, the next flush inserted it again in silence, with a
  new id. So it did with a new entity that was removed before its first flush. `persist()` and `save()` give it
  a new row, and so does a cascading relation that gains it after the flush (SPEC-001 §8.5).
- **A soft-deleted entity gets no second row.** `persist()` after the flush of its removal inserted one, which was
  deleted from its birth, or failed because the id was taken or `readonly`. So did `save()` after a `find()`, and
  a collection that gained the entity did not give it its key. They write to the row that it has, and it stays
  deleted until `restore()` (SPEC-001 §8.5).
- **`restore()` writes what changed in the entity since its removal**, and inserts in the same flush the children
  that it gained meanwhile. The changes were lost in silence.
- A change to a soft-deleted entity that `withTrashed()` or a relation gives again in the session that removed it
  is written. It was lost in silence.
- An entity whose row was deleted for good, after a soft delete, gets a new row that is not deleted. `persist()`
  inserted it with the mark of the removal.
- **A removal leaves a child that went to another parent.** A collection that was read before the move still
  held the child, so `remove()`, `forceDelete()` or a soft delete of the old parent took it along. So did the
  removal of a child's former parent with a new child that a `belongs_to` gives to another, and a second
  `remove()` of a deleted parent with whatever its collection held.
- A soft delete whose cascade reaches a new entity that nobody persisted no longer fails with an
  `OptimisticLockException`, nor marks the row with the id 0. The entity is not inserted.
- What a parent gained before its soft delete in the same flush takes its key. It took it only when it had been
  persisted through the parent.
- A row that a parent gained before the same flush deletes that parent stays where it was. It was given the key of
  the parent first, so the DELETE took it along under `ON DELETE CASCADE`, or failed.
- **A second `remove()` of a removed entity, or `save()` of it, leaves other rows alone.** When the database had
  given its id to another row, as SQLite does, the first deleted that row, or marked it as deleted, and the
  second wrote over it. The removal now sends nothing, and `save()` inserts.
- What referred to an entity that is persisted again follows it to its new row in the same flush. It did so one
  flush later, and took along children that had gone to another parent. When the new row has the old id, the key
  that `ON DELETE SET NULL` cleared is written again.
- An entity with a version that is persisted again starts at version 0, like its row. Its next update failed
  with `OptimisticLockException`; so did the removal of a parent after that of its child, and the removal of a
  new entity, on its own or with the parent that held it.
- A row that refers to a new entity whose generated id has a default, such as `0`, gets the generated id in the
  same flush. It got the default, and the id one flush later. When a listener or a callback persists the entity
  while a flush runs, the next flush inserts it and writes the key; it wrote the `0`, or failed on it.
- A new entity takes its key from the parent whose collection holds it at the flush. One that held it at
  `persist()` and let it go before the flush gave it too.
- A flush no longer refuses (5347) an entity that another relation reaches by its cascade.
- A soft delete evicts the children that it reaches from the entity cache; `find()` in another session still
  returned them. A cached row is evicted under the id that it had, also when its entity has a new one.
- A relation that cascades persist inserts no copy of an entity that another session read. The copy got a new row,
  and the entity its id. A `belongs_to` now takes the id that the entity has, and a parent that gains it writes its
  key to the entity's own row (SPEC-001 §8.4). One SELECT tells whether the row is there. It applies to ids that the
  database generates; where the application gives them, the INSERT still fails on the id that is taken.
- An entity without a column to fill, such as one that maps only its generated id, is inserted. The flush reported
  success and wrote nothing.
- The cascade of a removal leaves a child that was soft-deleted before as it is. It wrote the moment of the deletion
  again and raised the version, and `preRemove` and `postRemove` ran a second time.
- A relation that gives a `readonly` foreign key another value is refused with `PropertyNotWritableException` (5211),
  such as two relations over the same key that name different rows. The flush ended in an `Error` of PHP.
- A statement that fails reaches the `QueryLogger`, once however often it was retried. If your logger counts or times
  statements, it now counts the failed ones too.

## [8.3.0] — 2026-12-28

### Security

- `ReadModelQuery::withCache()` neither reads nor fills the cache inside a
  transaction; such a query now reads the database every time. The key of an entry
  holds the SQL and its bindings, not the tenant, so where only row-level security
  tells the tenants apart, rows read for one tenant could answer the same query of
  another. Rows of a transaction that was rolled back could stay in the cache too.
  If your application used `withCache()` inside transactions, call
  `QueryCache::clear()` once after the upgrade.
- `CompositeCursorPage::decodeCursor()` throws `InvalidCursorException` for a
  malformed or empty cursor, as its documentation said. It returned an
  empty map, and `buildWhereFragment()` then filtered nothing, so a forged
  cursor read the list from its start. Code that decoded an empty string for
  the first page passes `[]` to `buildWhereFragment()` instead.
- `EntityGenerator` writes the names of tables and columns as data. A name with
  a quote or a path in it became code in the generated class, or a file outside
  the directory.
- `paginate()`, `ReadModelQuery::cursorPaginate()` and
  `CompositeCursorPage::buildWhereFragment()` refuse a cursor with
  `InvalidCursorException` when the value of a sort column is a list or a map;
  `paginate()` also when the id is null. A list or a map was bound as the text
  `Array` with a PHP warning. The last two still ignore the values of other
  columns.

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its support ends.
  Exception 3.0 changes no class, family, code or message of the exceptions of this package. Only code that
  uses `InvalidCodeBlockException`, `InvalidErrorCodeTableException` or `InvalidFailureException` of
  `kariricode/exception` may have to change: 3.0 replaces the last two by six classes, and every one is
  built by a named constructor. See its
  [upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
  `kariricode/console` ^7.1 is required with it, the first version for Exception 3; if your application has
  commands of its own, read the changelog of Console 7.0 and 7.1.
- The package declares ASVS 5.0 level 2; it declared level 1. SECURITY.md shows the evidence for each row and
  what stays with the application.
- For the development of this package only: the tests of what must be refused form the group `fail-closed`,
  which `composer security` runs, and the cognitive complexity of a method is at most 15 by the rule of DevKit.
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Fixed

- A cursor that holds a date goes on to the next page. The date was encoded as
  an object, and the comparison with the column failed. SQLite compares dates
  as text, so there the column must hold them as the ORM writes them
  (`Y-m-d H:i:s.u`, in UTC).
- `cursorPaginate()` finds its default cursor when the first property of the
  read model is in camelCase and its column in snake_case.
- A `Specification` without a condition adds none to the query, which was
  `AND ()` and failed. The `NotSpecification` of it selects no row, as
  `isSatisfiedBy()` answers.
- On PostgreSQL a many-to-many relation from a tenant-scoped entity to a global
  one is read with the tenant active. Outside a repository read it was not, and a
  pivot table under row-level security gave an empty list.
- An insert of a tenant-scoped entity that maps no `tenant_id` is refused with
  `TenantColumnUnmapped`. It was refused as the row of another tenant.
- `findAllAs()` keeps the default of a constructor parameter that has no
  column, or whose column is `NULL` when its type takes none. It passed null,
  which failed with a `TypeError` in a type that takes none.
- `EntityGenerator` writes classes that the ORM can read rows with, except for
  a `BYTEA` of PostgreSQL, which still has no converter. A decimal
  was a `float` that its converter could not fill, a `TIME` a date, and an
  `INTERVAL` or `POINT` an `int`; a `DOUBLE` of MySQL was a string; the parts of
  a composite key had no type; a key or version column such as `address_2` or
  `lock_version` lost its name. `BIGINT`, `SMALLINT` and `TEXT` keep their
  types, so a schema comparison no longer proposes to shrink them. A `version`
  that is a text and a soft-delete column that is `NOT NULL` or a number are
  plain columns.
- Composer requires `ext-pdo`: `Core\Connection\Connection` opens the database with PDO, so an installation without
  it failed at run time.
- `AbstractRepository::lock()` outside a transaction says that the call
  needs an open one.
- On PostgreSQL a statement with a missing parameter fails alone. The server
  answers it with SQLSTATE 08P01, and the connection took the whole class 08 for
  a lost connection: it was quarantined, and every later call failed. A foreign
  table whose own server is away did the same (ADR-027).
- A PostgreSQL connection over SSL that is lost after a statement was sent is
  quarantined, and the statement fails with 08007, as without SSL. The text of
  that loss was not known, so a write that the server may have stored was
  reported as failed.

### Documentation

- The README opens with what the library is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101); its first example is a file that
  runs. The outbox guide says what the relay does when the publisher throws an
  `Error`: the attempt counts and the `Error` surfaces.
- `ReadModelQuery::cursorPaginate()` and the README say that it needs
  `orderBy()`: without it the first page returns a cursor that the next call
  refuses.

## [8.2.1] — 2026-12-23

### Fixed

- What a work writes after the database ended its transaction no longer stays.
  MySQL and MariaDB roll the whole transaction back on a deadlock, and MariaDB
  also when a row changed since its snapshot; the connection did not notice,
  and each later statement committed by itself. Now none is sent until the
  rollback: each fails with SQLSTATE 25P02 and the first failure as its previous
  exception (ADR-026).
- A deadlock in a flush inside `transactional()` on MySQL and MariaDB is
  replayed by `retryTransaction()`. It surfaced as `RollbackFailedException`, and
  the connection stayed inside a transaction that was over, so the next requests
  of that worker committed statement by statement.
- `commit()` raises `CommitFailedException` when PostgreSQL gave up the
  transaction at a failure that the work swallowed. PostgreSQL answers that
  COMMIT with a rollback, so nothing was stored, and yet `commit()` returned and
  the `afterCommit()` callbacks ran.
- `OrmServiceProvider` gives a connection that its first use opens (ADR-020).
  Building a service that needed the connection opened it, so with the database
  away an application could not list its console commands or answer a request
  that needs no query. A failure to connect now reaches the caller as
  `ConnectionException` where it uses the connection, not as a failure of the
  container, and the next use tries again. `new Connection()` connects at once,
  as before.

## [8.2.0] — 2026-12-22

### Added

- kariricode/console 7.0 is accepted next to 6.1 (`^6.1 || ^7.0`). The
  migration commands use its `Command`, `Input` and `Output` contracts, which
  7.0 does not change; the suites pass on both.
- `InvalidChunkSizeException::limitBelowOne()` and `sizeBelowOne()`.

### Fixed

- `paginate()` with a limit below one and `scan()` with a size below one
  raise `InvalidChunkSizeException` with a message that names their own
  parameter (`limitBelowOne()`, `sizeBelowOne()`); the message named
  `chunkSize`, which neither method has.

### Changed

- The baseline of the `orm-hydrate` lane is that of this release. It dated
  from 7.0.0, and the lane stood 31 and 34% below it, so the gate would have
  let a large regression pass.

## [8.1.2] — 2026-12-19

### Fixed

- Pagination discards the lookahead row before hydration. Before, that row
  entered the unit of work: it loaded its relations and took a snapshot, and
  the next flush wrote any post-load change to it. The cursor still comes
  from the last visible entity, and a page size below one raises
  `InvalidChunkSizeException` before querying (#25).

### Changed

- Faster reads; the mapping contract and the stored values are unchanged.
  Paired medians against the previous main on PostgreSQL, MySQL, MariaDB and
  SQLite ([Study 10](docs/performance-studies/10-validated-optimizations/IMPLEMENTATION.md)):
  - a page whose lookahead row had 1,000 related rows: 84–95% less time (#25);
  - 1,000 read models: 49–62% less, with constructor descriptors kept per
    class (#26);
  - 1,000 managed entities: 24–27% less, and a clean flush 23% less on
    PostgreSQL, with hydration descriptors kept per metadata (#27).
- PDO rows are returned as fetched, without rebuilding their keys (#22);
  snapshot columns are built in one pass (#23); polymorphic targets are
  grouped without copying the list per parent (#28).
- The mixed workload established no capacity gain. Under concurrent writes
  the limit is contention on the same rows, not the ORM
  ([Study 11](docs/performance-studies/11-reservation-saturation/REPORT.md)).

## [8.1.1] — 2026-12-19

### Fixed

- An application built on the KaririCode container boots the ORM and runs
  its migrations without a telemetry exporter: the exporter of
  `OrmTelemetry` is optional, and `isEnabled()` says whether one is set.
  Configured telemetry and PSR-3 logging keep their precedence (#18).

## [8.1.0] — 2026-12-19

Workers that relied on a transparent retry after a dropped connection must
open a new connection once one is quarantined: read SPEC-001 §6.1 and §6.3.

### Added

- `TransactionalAggregateRoot`, whose events stay pending until the outermost
  commit, and `KeyedCommitCallbacks`, which `Connection` implements, so each
  event is staged once per transaction across flushes (#16).
- A replayed outbox event with the same ID, type and JSON data is stored
  once; a different type or payload under the same ID raises
  `OutboxEventConflictException` (5240) and rolls the flush back (#16).
- `CommitFailedException::outcomeUnknown()` with `$outcomeUnknown`, and
  `RollbackFailedException::afterFailure()`, which keeps the initiating
  failure as the previous exception and the cleanup failure in
  `$cleanupFailure` (#16).
- `ConnectionQuarantinedException` (5282) and
  `ConnectionException::invalidNativeHandle()` (ADR-025).

### Changed

- A transport failure after a statement or a COMMIT was sent quarantines the
  connection, also outside a transaction: nothing is retried, the statement
  raises SQLSTATE 08007 and the COMMIT `outcomeUnknown`, and every later call
  raises `ConnectionQuarantinedException` (#16, ADR-025).
- A failed savepoint release or rollback keeps the transaction depth and its
  callbacks, so the owner can unwind it; a rolled-back flush detaches the
  unit of work and identity map on the built-in connection (#16).
- `OutboxWriter::writeAll()` requires an active transaction, and
  `Session::forTenant()` checks the connection before each request (#16).

### Security

- `ConnectionException::$dsn` holds the DSN with its credentials redacted, as
  its documentation says; it held the DSN as given (ADR-025).

## [8.0.0] — 2026-12-19

Breaking: read [docs/ORM-REVIEW.md](docs/ORM-REVIEW.md) before upgrading.

### Added

- Tenant scope resolved and checked before identity hits, relation queries
  and writes; transactional row locks; `Session::retryTransaction()` for
  aborts the database reports; `OutboxRelay`, an indexed outbox relay with
  locked rows and bounded attempts; opt-in constructor hydration
  (`MapPromoted`), compiled metadata (`MetadataCompiler`), detached scans,
  `BulkOperator::insertBatches()`, `OrmTelemetry` and `migrate --dry-run`
  (#13).
- `UnsafeQueryRule`, `TenantBreach` and `OutboxDelivery`, and the classes
  `RetryNotAllowedException`, `OutboxRowChangedException`,
  `MigrationInTransactionException`, `BatchInsertMismatchException` and
  `InvalidRelayAttemptsException` (ADR-024, #14).

### Changed

- A tenant cannot be switched inside a tenant context or a transaction, bulk
  writes on tenant-scoped tables are refused, an application that scopes by
  tenant maps `tenant_id`, and a removal checks the expected version (#13).
- `UnsafeQueryException` and `TenantBoundaryException` have one named
  constructor per refusal and carry it as a typed `$rule` or `$breach`; the
  codes #13 appended after their ranges move into them (ADR-022, ADR-024, #14).
- `OutboxRelay::poll()` returns an `OutboxDelivery` instead of a string (#14).

### Security

- A repository refuses a specification that starts with OR, on every table:
  it joined the soft-delete, discriminator and scope predicates as an OR
  branch and could return the rows they exclude (#14).

### Fixed

- An `\Error` of the outbox publisher costs the event one attempt and is
  thrown again after the commit; before, it rolled the claim back, and the
  relay picked the same event forever (#14).

## [7.1.0] — 2026-12-18

### Added

- `migrate`, `migrate:rollback`, `migrate:status` and `make:migration`,
  commands of kariricode/console, now a dependency, and
  `MigrationServiceProvider`, which binds them (ADR-023).
- `MigrationDirectory` loads the migrations of a directory in version order;
  `MigrationGenerator::blank()` writes an empty migration.
- `extra.kariricode.recipe`: what `kcli add orm` writes in an application.

## [7.0.0] — 2026-12-17

Conformance with KaririCode Specification 4.8.1: one final class per
failure, an interface per block, typed failure data, names of the domain
and a hydration lane (ADR-022). Codes and families stay, but the optimistic
lock moves to its Conflict base.

### Changed

- **Breaking:** each `OrmCode` case has its own final class with a private
  constructor that fixes it: 58 classes replace `MappingException`,
  `QueryDefinitionException`, `MigrationException`, `TransactionException`,
  `HydrationException`, `SoftDeleteException`, `EntityNotFoundException`,
  `RepositoryException`, `SpecificationException` and `TenancyException`,
  whose names are now interfaces the classes of their block implement, so a
  `catch` of them keeps working. SPEC-001 §13 lists every class and its
  named constructors.
- **Breaking:** the seven classes with one code keep their names behind a
  private constructor; `new` on an exception fails outside its class.
- **Breaking:** `Core\Cache\Psr16EntityCache` is `SharedEntityCache`,
  `Core\Cache\QueryCache\Psr16QueryCache` is `SharedQueryCache` and
  `Core\Logging\PsrQueryLogger` is `ApplicationLogQueryLogger`.
- **Breaking:** the named constructors of a failed connection, commit,
  rollback, tenant activation and migration no longer take the driver's
  error text; it stays the previous exception, and no message repeats it
  (E-047).
- **Breaking:** `OptimisticLockException` extends the Conflict base of
  kariricode/exception, as ADR-021 planned; a `catch` of `Runtime` still
  takes it.
- Every failure carries typed data (`$class`, `$property`, `$column`,
  `$version`, `$id`, …); a refused value keeps only its type
  (`$valueType`).
- 447 tests carry `#[Test]` and no `test` prefix (§19.8).
- Seven loops that spread an array into itself on each iteration collect
  their parts and merge them once (KC-PERF-007 of Devkit 1.9.0).

### Added

- The lane `orm-hydrate` and `composer perf-cachegrind`: 1,000 rows per pass
  hydrated and extracted, against the baseline in
  `tools/quality/devkit-instructions.json` (§13.4).
- Devkit 1.9.0 in CI, pinned by its SHA-256.

### Dependencies

- kariricode/exception `^2.1.0`, the first with `ConflictException`.

## [6.0.0] — 2026-12-16

The folders of `src/` follow the project structure of the KaririCode
Specification (§31). No behaviour changes: the moved classes keep their
names and their code, and only their namespaces change.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folders of the domain move under `Core/`. Update the imports:

  | 5.x | 6.0 |
  |---|---|
  | `KaririCode\ORM\Behavior\` | `KaririCode\ORM\Core\Behavior\` |
  | `KaririCode\ORM\Bulk\` | `KaririCode\ORM\Core\Bulk\` |
  | `KaririCode\ORM\Cache\` | `KaririCode\ORM\Core\Cache\` |
  | `KaririCode\ORM\Clock\` | `KaririCode\ORM\Core\Clock\` |
  | `KaririCode\ORM\Connection\` | `KaririCode\ORM\Core\Connection\` |
  | `KaririCode\ORM\Flush\` | `KaririCode\ORM\Core\Flush\` |
  | `KaririCode\ORM\Hydration\` | `KaririCode\ORM\Core\Hydration\` |
  | `KaririCode\ORM\Identity\` | `KaririCode\ORM\Core\Identity\` |
  | `KaririCode\ORM\Logging\` | `KaririCode\ORM\Core\Logging\` |
  | `KaririCode\ORM\Mapping\` | `KaririCode\ORM\Core\Mapping\` |
  | `KaririCode\ORM\Migration\` | `KaririCode\ORM\Core\Migration\` |
  | `KaririCode\ORM\Outbox\` | `KaririCode\ORM\Core\Outbox\` |
  | `KaririCode\ORM\Pagination\` | `KaririCode\ORM\Core\Pagination\` |
  | `KaririCode\ORM\Query\` | `KaririCode\ORM\Core\Query\` |
  | `KaririCode\ORM\ReadModel\` | `KaririCode\ORM\Core\ReadModel\` |
  | `KaririCode\ORM\Relation\` | `KaririCode\ORM\Core\Relation\` |
  | `KaririCode\ORM\Repository\` | `KaririCode\ORM\Core\Repository\` |
  | `KaririCode\ORM\Schema\` | `KaririCode\ORM\Core\Schema\` |
  | `KaririCode\ORM\Specification\` | `KaririCode\ORM\Core\Specification\` |
  | `KaririCode\ORM\Tenancy\` | `KaririCode\ORM\Core\Tenancy\` |
  | `KaririCode\ORM\UnitOfWork\` | `KaririCode\ORM\Core\UnitOfWork\` |

- The tests mirror the new folders and `tests/` keeps only the three
  suites of §31 with the prelude of the examples and the fixtures and
  support they share (`Regression` becomes `Integration/Regression`).
- The lock moves to kariricode/contract 2.16.0 and kariricode/exception
  2.1.11.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31, and `NamedArgumentsTest.php` keeps the calls
  to §30, on every run.

## [5.1.0] — 2026-12-12

### Fixed

- `OptimisticLockException` implements `Conflict` of kariricode/contract
  2.14: it is the category KaririCode Specification ADR-001 gives an
  optimistic lock (HTTP 409, gRPC ABORTED, a queue retry with backoff),
  instead of a plain Runtime failure that edges answered 503 and UNAVAILABLE.
  It keeps its Runtime base, so existing catches of `Runtime` or of that base
  keep catching it; its code and message do not change (ADR-021).

### Changed

- Requires kariricode/contract `^2.14.1`, which declares `Conflict`.

## [5.0.0] — 2026-12-06

Every mapping option the ORM read is applied (ADR-018), the exceptions carry the codes of the ecosystem registry (ADR-019), and the clock, the logger, the caches and the container meet the ORM through PSR interfaces (ADR-020). The entries marked **Breaking** change public API, contracts or the stored datetime values: read them before upgrading from 4.8.1.

### Security

- `QueryBuilder::orderBy()` wrote the `OrderBy` column into the SQL as given; only the direction was checked, so a sort column taken from a request could carry SQL. The column now resolves like a WHERE column: a mapped property becomes its column, any other name must be a plain identifier (`QueryDefinitionException` 5227) (`QueryBuilderSqlTest`).
- With a WHERE-based tenant strategy (MySQL), `find($id)` carried no tenant predicate, so a known id read another tenant's row, while every other read added the predicate to every entity, which broke global tables whenever a tenant was active. The predicate now applies to tenant-scoped entities (`#[Entity(rlsEnabled: true)]`) in every repository read, `find()` included, and global entities carry none (`SqliteWhereTenantIsolationTest`, and `MySqlWhereTenantIsolationTest` in the CI `databases` job). On MySQL, mark tenant-scoped entities with `rlsEnabled: true`, as on PostgreSQL.

### Changed

- **Breaking:** exceptions extend the kariricode/exception base of their family and carry an `OrmCode` case (prefix `ORM`, block 5200–5399; `getCode()` returns the same numbers): Runtime on `RuntimeException`, NotFound on `NotFoundException` (`\OutOfBoundsException`), Protocol on `ProtocolException` (`\UnexpectedValueException`), Configuration on `ConfigurationException` (`\InvalidArgumentException`) and Validation on `ValidationException` (`\DomainException`). Messages open with `[ORM_code]`, control characters are escaped, and property or field names a request can supply are quoted and cut at 128 characters. A `catch (\RuntimeException)` no longer catches `MappingException`, `RepositoryException`, `SoftDeleteException`, `QueryDefinitionException` or `SpecificationException`; catch `OrmException` or the contract family. `kariricode/exception` ^2.0.3 is a new runtime dependency (`ExceptionConformanceTest`, `CodeBlockRegistryTest`). ADR-019.
- **Breaking:** datetimes are stored as UTC. `DateTimeImmutableConverter::toDb()` converts the instant to UTC before formatting it (it wrote the wall-clock time of the value's own zone, so one instant given in two zones stored two different texts), and `toPHP()` reads text without an offset as UTC and returns UTC instances whatever `date.timezone` says. `Connection` sets the session time zone to UTC on PostgreSQL and MySQL/MariaDB, so `NOW()` and `CURRENT_TIMESTAMP` defaults agree with what the ORM writes; `TimestampableBehavior`, the audit stamp and the soft-delete stamp take the current instant in UTC; MySQL datetime columns are `DATETIME(6)`. Rows written earlier in another zone need a one-off conversion (`TypeConverterTest`, `PostgreSqlUtcSessionTest`, `MySqlUtcSessionTest`).
- **Breaking:** the post-flush hooks wait for the outermost commit. The cache eviction, the `postPersist`, `postUpdate` and `postRemove` callbacks and the `postFlush` listeners run through `DatabaseConnection::afterCommit()`: at once after a flush of its own, after the outer COMMIT inside `Session::transactional()` (they ran before it, on the savepoint), and never when the enclosing transaction rolls back, so no observer acts on rows that were not committed (`AfterCommitFlushTest`).
- **Breaking:** `EntityCache` stores rows, not instances: `get()` returns `array|null`, `set()` takes a row and a nullable TTL. `#[Cacheable(ttl)]` is nullable (null takes the region's TTL) and `ClassMetadata::$cacheTtl` with it.
- **Breaking:** `DomainEventPublisher` is a `FlushListener` and `flushAndPublish()` is gone: its drainer always got nothing, because the flush had drained every written aggregate into the outbox. Register the publisher with `Session::addFlushListener()`; it dispatches the events of each committed flush.
- `postFlush()` receives the domain events the flush wrote to the outbox under `events`.
- `Session::transactional()` passes the session to the operation, as Doctrine's `wrapInTransaction()` does.
- `MigrationGenerator` versions are `Ymd_His_u` in UTC (`Ymd_His` in the default zone before): two generations within one second no longer share a version and a file, and an existing file is never overwritten (`MigrationException::versionTaken()`, 5297). Older `Ymd_His` versions still sort first.
- Documentation (G2) and named arguments (§30), 2026-12-06: every type in `src` states its role, preconditions, thread-safety, side effects, an example and references (Spec V4.3.3 §17, C1–C5), written against the code; claims the code did not honour were corrected, and what is mapped but not applied is listed in QD-V433-COMPLIANCE §5. References to the retired ADR-ORM-NNN numbering point to the current ADRs or SPEC-001; the remaining Portuguese comments are in English. Calls with three or more arguments name them, and `tests/Conformance/ArfaConformanceTest` (23 rules, §17 and §30 among them) keeps both. Inline test fixtures moved to their own files (PSR-4).
- `RelationLoader::withUnitOfWork()` returns a loader whose entities the unit of work tracks; `Session` wiring uses it (see Fixed).
- **Breaking:** `RelationLoader::loadLazy()` returns `?Entity`: null when the IdentityMap holds the id for another class of the target's single-table hierarchy, as Doctrine's `getReference()` answers.
- `MetadataRegistry::get()` of a single-table subclass reads its root too, so `has()` answers for the root under which its rows are tracked and cached.
- `AuditableBehavior::createTableStatements()` gives the audit table DDL one statement at a time; `createTableDdl()` joins them.

- `#[Entity]` on a class that does not implement `KaririCode\ORM\Contract\Entity` is refused when the metadata is read (`MappingException::notAnEntity()`, 5210); hydration already needed it.
- Type converters refuse arrays, objects and malformed dates (`HydrationException::valueNotConvertible()`, 5215; reported as 5212 with the entity and property while hydrating) instead of casting them; an unknown backed-enum value or a value of the wrong kind is 5214 instead of a `ValueError`.
- `CursorPage::decodeCursor()` refuses a cursor that is not a column→value map (`InvalidCursorException`); `CompositeCursorPage::decodeCursor()` returns `[]` for it.
- `RepositoryFactory` refuses a class named like a convention repository that does not extend `AbstractRepository` (5312).
- `QueryLogger::log()` documents positional bindings (`array<int|string, mixed>`), which `Connection` already passed.
- `ReadModelHydrator` drops a class template none of its methods used; `GenericRepository` is generic over its entity.
- `Session::flush()` documents `QueryException` (a failed statement; the transaction is rolled back) next to `TransactionException`, which is now documented for a failed COMMIT only.

### Removed

- **Breaking:** `Repository::findOrFail()` and `AbstractRepository::findOrFail()`, deprecated since 4.7.0: use `get()`.
- **Breaking:** `#[SoftDeletable(type:)]`, which nothing read: the stamp's type is the mapped column's.
- **Breaking:** the constructor parameters unused since 4.6.0, whose removal was scheduled for this major: `$connection` of `AbstractRepository`, `GenericRepository` and `RepositoryFactory` (queries go through `TenantConnectionFactory`), and `$metadata` and `$hydrator` of `Session`.

### Added

- `#[Id(strategy: 'sequence')]` takes the id from a database sequence when the entity is persisted, so it is known before the flush (it was accepted and behaved like neither `assigned` nor `identity`: the id column was left out of the INSERT and never read back). `nextval()` on PostgreSQL, `NEXTVAL()` on MariaDB; the name defaults to `{table}_{column}_seq`; `allocationSize: n` reserves n ids per value for a sequence created with `INCREMENT BY n`; `BulkOperator` assigns them too; an id set before `persist()` is kept. SQLite refuses it (`MappingException::sequenceNotSupported()`, 5342); an unknown strategy (5341) or an allocation size below 1 (5343) is refused when the metadata is read (`SequenceGeneratorTest`, `PostgreSqlSequenceIdTest`, `MySqlSequenceIdTest`). ADR-018.
- `Dialect::nextSequenceValueSql()` (a breaking change for custom dialects) and `DialectResolver::forDriver()`.
- The second-level cache works without the application's help: `AbstractRepository::find()` reads through it after an IdentityMap miss and stores what it reads; the unit of work evicts the rows of the entities a flush changed or removed after the outermost commit; `BulkOperator::withCache()` evicts the class after `update()`, `delete()` and `upsert()`. `CacheRegion::$maxItems` bounds a region, evicting the least recently used row, and `#[Cacheable(ttl)]` sets an entity's TTL; both were carried and never used. A tenant-scoped entity cannot be cacheable (`MappingException::cacheableTenantScoped()`, 5344). Composite ids are keyed in a canonical order (`EntityCacheReadThroughTest`, `SecondLevelCacheTest`).
- Schema tooling on every database: `SchemaComparator` and `EntityGenerator` read the live schema through the Dialect's catalog queries (`information_schema` on PostgreSQL and MySQL, where the `public` schema now means the current database; the pragma functions on SQLite, which had none). The comparison covers the embedded columns and the `#[Index]` declarations, which were not read (`ClassMetadata::$indexes`, `$embeddedColumns`; an index on an unmapped column is `MappingException::unknownIndexColumn()`, 5345). `MigrationGenerator` takes a Dialect and writes its DDL: new tables get their primary key, which they lacked, and their identity column; a sequence-strategy entity's sequence is created and dropped with its table; type changes, column and index drops follow the database (`SqliteSchemaRoundTripTest`, `PostgreSqlSchemaRoundTripTest`, `MySqlSchemaRoundTripTest`, `MigrationGeneratorDialectTest`). `AuditableBehavior::createTableStatements()` writes the audit table for the Dialect given. `Dialect` gains the catalog and DDL methods (a breaking change for custom dialects).
- `#[Relation]` options are applied (they were read and ignored). `fetch` takes a `RelationLoadMode` or its value: eager relations load in batch with the entities a repository or the loader hydrates, nested ones too; lazy ones (the default) become a ghost for a `belongs_to` and a `LazyCollection` for a to-many property whose type accepts it, read on first use. Ghosts are in the IdentityMap from their creation, a read of their row fills them without their query, and a missing row throws `EntityNotFoundException`. `cascade: ['persist', 'remove']` carries persist (at persist and, by reachability, at each flush) and remove (loading lazy relations; children deleted first); foreign keys follow the references and the inserts run parents first; a new entity behind a relation that does not cascade is refused (5347). Polymorphic relations load by their stored type through the `MorphMap` that `MetadataRegistry` carries and write the type with the key (5348 for an unknown type); an invalid option is 5346 (`FetchModeTest`, `CascadeTest`, `PolymorphicRelationTest`). `RelationMetadata::$fetch` is a `RelationLoadMode` (breaking).
- PSR interfaces at the seams (ADR-020), after kariricode/contract's "PSR first": a PSR-20 `ClockInterface` wherever the ORM reads the current instant (`TimestampableBehavior`, `AuditableBehavior`, the soft-delete stamp of `UnitOfWork`, `MigrationGenerator`, `SecondLevelCache`, `ArrayQueryCache`), `UtcClock` by default; `PsrQueryLogger`, a `QueryLogger` on PSR-3 (debug records without binding values, warnings past `slowQueryMs`); `Psr16EntityCache` and `Psr16QueryCache` for caches shared between processes, invalidated by version tokens a lost token cannot undo. `DomainEventPublisher` takes a PSR-14 dispatcher as `$dispatcher->dispatch(...)`. psr/clock, psr/log and psr/simple-cache are runtime dependencies (`ClockTest`, `PsrQueryLoggerTest`, `Psr16EntityCacheTest`, `Psr16QueryCacheTest`).
- `OrmServiceProvider`, a kariricode/contract `DI\ServiceProvider` that binds the Session and its collaborators and uses the PSR-20 clock, PSR-3 logger, PSR-16 cache and `UserContext` a container holds; a binding of the wrong type is `ServiceBindingException` (5361, ContainerFailure) (`OrmServiceProviderTest`).
- `DatabaseConnection::afterCommit()`: a callback for the outermost commit, dropped by the rollback of its level (`AfterCommitTest`); a new contract method.
- `#[PostLoad]` methods and `Behavior::onPostLoad()` run for every entity loaded from a row, behaviors first: repository reads, `stream()`, eagerly loaded relations and lazy ghosts when they initialize, once the whole result is hydrated; an IdentityMap hit is not loaded again. They were recorded and never called (`PostLoadTest`).
- Single Table Inheritance: `#[Discriminator]` on a root that carries `#[Entity]` maps a class hierarchy to one table (it was read and ignored: rows came back as the repository's class). A row is hydrated as the class its value names (`MetadataRegistry::forRow()`); INSERT, `BulkOperator::insert()` and `upsert()` write the class's value; every read path of a class selects its own and its subclasses' values, the root's included, so a row of a value the map lacks is not read (`MappingException::unknownDiscriminatorValue()`, 5349, if one is hydrated anyway). The IdentityMap and the second-level cache key a row by the root (`ClassMetadata::identityClass()`), so a row has one instance whichever class finds it, and `find()` of a class the row is not returns null. A lazy `belongs_to` whose target has subclasses loads eagerly; a ghost is filled only from a row of its class. `SchemaComparator` compares a hierarchy once, through its root, with the subclasses' columns nullable and their indexes. Subclasses take the root's table, soft delete and cache region and may audit apart; a subclass declaring `#[Entity]`, `#[Discriminator]`, `#[SoftDeletable]` or `#[Cacheable]` (`rootOnlyAttribute()`, 5351), a parent keeping a mapped property private (`inheritedPrivateProperty()`, 5350), a map entry outside the hierarchy or a concrete class without a value (`invalidDiscriminatorMap()`, 5206, reserved until now) are refused when the metadata is read (`SingleTableInheritanceTest`, `DiscriminatorConditionTest`). ADR-018.
- `UnitOfWork::stateOf()` and `Session::stateOf()` return the entity's `EntityState` (New, Managed, Removed, Detached), which no API returned. `postLoad()` and `stateOf()` are new methods of the `UnitOfWork` and `Session` contracts (a breaking change for other implementations).

### Fixed

- `BulkOperator` and `OutboxWriter` used PostgreSQL's SQL unless given a Dialect, so an upsert or an outbox write failed on MySQL without one; they follow the connection's driver now (`DialectResolver`), and a Dialect passed in still wins. The outbox writes `occurred_at` as UTC.
- Two migrators started together (two deploy nodes, say) both applied the pending migrations: `MigrationExecutor` took no lock. `migrate()` and `rollback()` hold a session lock for the whole run now (`pg_try_advisory_lock()` polled on PostgreSQL, `GET_LOCK()` on MySQL/MariaDB, none on SQLite); the second migrator waits up to `lockTimeoutSeconds` (60 by default), then throws `MigrationException::lockAcquisitionFailed()` (5291, reserved until now) (`PostgreSqlMigrationLockTest`, `MySqlMigrationLockTest`).
- SPEC-001 §13 lists every code `src/Exception` throws; 5203, 5210, 5215, 5234, 5271 and 5331 were missing.
- `#[Embedded]` columns were hydrated but never written: `UnitOfWork` inserted only the id and the `#[Column]` columns and compared only those for UPDATE, and `BulkOperator::insert()` and `upsert()` did the same, so an embedded object failed a NOT NULL column or was silently lost. Its columns are written and compared now, and a nullable embedded object stored as NULL columns reads back as null instead of an object of nulls (`EmbeddedWriteTest`, `BulkOperatorSqliteTest`).
- Entities `RelationLoader` loaded, eagerly or as lazy ghosts, went into the IdentityMap but were not tracked by the unit of work: a change to one, or to the same instance found later by `find()`, was never flushed. A loader from `withUnitOfWork()` tracks them; a lazy ghost also receives its embedded objects (`RelatedEntityTrackingTest`, the first test of `loadLazy()`).
- Every migration `MigrationGenerator` wrote was a fatal error when loaded: `up()` and `down()` were typed `Connection`, which the generated file does not import, against `Migration`'s `DatabaseConnection` (`MigrationGeneratorTest` loads and runs one).
- The audit table `MigrationGenerator` created (`entity_id`, `changed_by`, `changed_at`, `change_type`) lacked the columns `AuditableBehavior` writes (`entity_class`, `actor_id`, `created_at`): it emits `AuditableBehavior`'s DDL now, one statement each, with index names free of the schema's dot.
- The dialects mapped only `DateTimeImmutable` and `DateTime` as datetime keys, while `ClassMetadata` carries TypeRegistry keys (`datetime_immutable`, `bigint`, `boolean`, `jsonb`, `numeric` …): those mapped to `TEXT`, and `SchemaComparator` proposed `ALTER COLUMN … TYPE TEXT` for them (`DialectTest`).
- A loaded `#[Entity(readOnly: true)]` entity changed in memory was written by the next flush; the dirty check skips read-only entities now (`ReadOnlyEntityTest`).
- `ExceptionConformanceTest` read the codes with a regex that skipped messages containing a semicolon (5203, 5234, 5271) and, once the factories named their arguments, every `code:` one; it reads the AST now and requires a literal code in every `new self()`.
- The second-level cache and the relation loader keyed composite ids by the string `Array`, so different ids shared a key; they are serialized now. The audit row stores a composite id as JSON instead of `Array`.
- `Connection::fetchAll()`, `fetchOne()` and `fetchGenerator()` return rows under string keys, as documented.
- Eager loading failed for every relation declared with the documented types: `RelationLoader` read only `hasOne`, `hasMany`, `belongsTo` and `belongsToMany`, while `#[Relation]` defines `has_one`, `has_many`, `belongs_to` and `many_to_many` (`Relation::HAS_ONE` and so on). Both spellings load now (`EagerLoadingTest`).
- An audited UPDATE failed the flush on SQLite: the audit INSERT called `NOW()`. Its `created_at` is computed in PHP and bound, like the soft-delete stamp. `#[Auditable(withActor: false)]` bound `:audit_actor` without the column, which PDO refuses; the actor is bound only with its column (`AuditableBehaviorTest`, `FlushLifecycleTest`).
- `QueryBuilder::where()` and `whereIn()` on a table-qualified name (`u.email`) wrote the placeholder `:u.email_0`, which is no valid PDO parameter name; the dot becomes an underscore (`QueryBuilderSqlTest`).

### Tooling

- Every gate of Spec V4.3.3 §29.1 runs in `composer check` and in CI: PHPStan level max on `src` and `tests` with the strict and PHPUnit rules and cognitive complexity ≤ 15 (268 errors at level max before, `src` only), Psalm error level 1 (439 before), `kcode complexity` with `tools/complexity-baseline.json` (15 accepted public-API breaches, 30 violations before) and Infection at MSI ≥ 80% (ADR-017, QD-V433-COMPLIANCE). `composer security` adds the secret scan, `composer sbom` writes CycloneDX 1.5, and CI runs the suites on PHP 8.5 with the lowest dependencies.
- `UnitOfWork::flush()`, `AbstractRepository::find()`, `RelationLoader::loadBelongsTo()`, `SchemaComparator::diffEntity()`, `MigrationGenerator::buildDownSql()`, `EntityGenerator::render()` and `ReadModelQuery::buildSql()` are split into private steps with the same order and failure handling.
- CONTRIBUTING.md and SECURITY.md added.
- CI runs the integration suite against PostgreSQL 16 and MariaDB 10.11 service containers, pinned by digest, with `--fail-on-skipped`: the 30 real-database cases (RLS, advisory locks, persistence, read-model cursor) passed on their first run. A newer push cancels the older run of the same ref.
- MSI from 67% to 88.8% (1871 mutants on the code the suites run): SQLite tests of each statement a flush writes (SQL, bindings, callbacks, flush listeners, outbox rows, rollback), of `BulkOperator`, `Connection`, `ReadModelQuery`, eager loading and the three dialects, field-by-field mapping tests and exact-SQL `QueryBuilder` tests; 325 tests in all. Code that only produced equivalent mutants was simplified with the same behaviour: redundant conditions in `UnitOfWork` and `AttributeReader`, an unreachable throw in the soft delete, the query logging `Connection` repeated four times, the type comparison of the dialects.
- Imported into KaririCode-PHP/orm. The toolchain comes from KaririCode Devkit, pinned in `devkit.php`, with the root configs (ADR-017); `require-dev` is gone and `composer.lock` is committed (kariricode/contract 2.12.0).
- PER-CS 2.0 applied to 27 files and enforced by `composer cs-check`.
- CI ran code style, PHPStan (level 5), the suites and `composer security` until the gates above were wired.

## [4.8.1] — 2026-10-04

### Fixed
- **Section markers.** 4.7.0 measured the 72 characters over the whole line, indentation included; the ecosystem convention (Router, Authorization, Parser, Authenticator) measures from `//`. The renames of 4.8.0 had also changed the length of markers that contain class names. 93 markers corrected; `tests/Conformance/SectionMarkerTest` now enforces the rule.

## [4.8.0] — 2026-10-04

Names and accessors follow Spec V4.3.3 §16 and §18 (ADR-016). Breaking changes ship as a minor version (no installable release yet).

### Changed — breaking
| Before | After |
|---|---|
| `EntityManager` | `Session` |
| `Contract\EntityManager` | `Contract\Session` |
| `Schema\SchemaManager` | `Schema\SchemaComparator` |
| `Session::getUnitOfWork()` | `Session::$unitOfWork` (`{ get; }` on the contract) |
| `Session::getTenantContext()` | `Session::$tenantContext` |
| `Tests\Support\EntityManagerFactory` | `Tests\Support\SessionFactory` |

### Fixed
- `BulkOperator::insert()`, `update()`, `delete()` and `upsert()` accepted `chunkSize < 1`, which made `array_chunk()` throw `ValueError`. They now throw `QueryDefinitionException::invalidChunkSize()` (5331, `Validation`) before any other check. The guard comes from the retired "4.6.0" line of the database chat; `tests/Regression/BulkChunkSizeTest` fails without it.

## [4.7.1] — 2026-10-04

### Fixed
- **`InMemoryContextStorage` did not load against the published `kariricode/contract` 2.11.0.** The contract declares `store(string $type, object $value)`; 4.7.0 implemented `store(object $value)`, because the local contract fixture used in 4.7.0 had the wrong signature. With the real contract the class failed with a fatal declaration error. Slots are now keyed by the type the caller names, and `TenantContext` stores `TenantScope::class`. Reintroducing the old signature makes the suite fail.

## [4.7.0] — 2026-10-04

Alignment with `kariricode/contract` 2.11 and KaririCode Specification V4.3.3 (ADR-015). Breaking changes ship as a minor version, following the ecosystem rule for packages without an installable release (major = specification generation).

### Changed — breaking
- **Exceptions (§8.4).** `OrmException` is a marker interface extending `Contract\Exception\ExceptionInterface`. Every exception extends `\RuntimeException` (inheritance depth 2) and implements exactly one family: `Validation`, `NotFound`, `Configuration`, `Protocol` or `Runtime`. New classes:
  - `QueryDefinitionException` (`Validation`) for builder misuse;
  - `InvalidCursorException` (`Protocol`, mapped to HTTP 400) for client cursors;
  - `FlushListenerException` (`Runtime`).
- **Error codes** moved to the ORM's registry block 5200–5399; the 9000–9499 codes overlapped Console, I18n, Tenancy and CLI and are retired. Map:

  | Old | New | Old | New | Old | New |
  |---|---|---|---|---|---|
  | 9001–9009 | 5201–5209 | 9151–9154 | 5231–5234 | 9251–9252 | 5271–5272 |
  | 9051–9053 | 5211–5213 | 9155 | 5235 | 9301 | 5281 |
  | 9101 | 5221 | 9156 | 5236 | 9351–9355 | 5291–5295 |
  | 9102 | 5222 | 9201–9202 | 5241–5242 | 9401–9402 | 5301–5302 |
  | 9103 | 5230 | 9210–9212 | 5251–5253 | 9451–9452 | 5311–5312 |
  | 9104–9106 | 5224–5226 | 9220 | 5261 | — | — |

- **Messages** no longer echo identifiers, stored values, cursors, tenant ids or driver text (E-047). Details stay on the previous exception; `QueryException` carries the SQLSTATE.
- **`DomainEvent`** extends `Contract\SerializableData` and exposes `eventId`, `eventType` and `occurredAt` as `{ get; }` properties. `getEventId()`, `getEventType()`, `getOccurredAt()` and `jsonSerialize()` are removed (E-001); the outbox uses `json_encode($event)`.
- **`TenantContext`** stores a `TenantScope` in a `Contract\Context\ContextStorage` (§12). The default is `InMemoryContextStorage`; long-running runtimes inject their own.
- **`Connection`** accepts `Contract\Resilience\RetryPolicy`. `Connection\RetryPolicy` is renamed `TransientFailureRetryPolicy` and implements the port.
- **Composer:**
  - the `require` gains `kariricode/contract ^2.11`, interfaces only; a path repository is needed until 2.11.0 is tagged;
  - `extra.arfa` is replaced by `extra.kariricode`.

### Added
- `Repository::get()`, which throws `NotFound` (§9.3, E-036); `findOrFail()` is a deprecated alias.
- Conformance suite (`tests/Conformance`): exception families, depth, code range and uniqueness, no `throw new` outside factories.
- Regression suite (`tests/Regression`): reconstitution bypasses `set` hooks and skips virtual properties; tenant contexts are isolated.
- ADR-015 and `docs/quality/QD-V433-GAP-ANALYSIS.md`, a measured list of the V4.3.3 gaps still open.

### Fixed
- **Hydrator (§9.2, E-041).** It wrote with `ReflectionProperty::setValue()`, which runs `set` hooks: stored rows were re-validated, and legacy data could be rejected on read. A mapped virtual property also threw `Error`. It now uses `setRawValue()`/`getRawValue()`, skips virtual properties and caches `ReflectionProperty`.

### Corrections to earlier releases
- **Devkit:** 4.6.1 recommended `kcode migrate` and shipped `devkit.php`. Where the Devkit conflicts with the Specification on tooling, the Specification prevails, so `devkit.php` is removed and the tools stay in `require-dev`.
- **Section markers:** 4.6.0 restored them to 77/78 columns and stated that the 72-column rule could not be found. The rule exists in the V4.0 code-quality directive; markers are now exactly 72 characters.
- **SPEC §18** listed `kariricode/rest-api` and `kariricode/graphql` as dependents without evidence; removed.
- **`DomainEvent::jsonSerialize()`:** the 4.5.0 docs called it compliant; under E-001 it is not.

## [4.6.1] — 2026-09-29

Validated against real servers: PostgreSQL 16.15, MariaDB 10.11.14 and SQLite.

### Fixed
- **PostgreSQL RLS writes never worked.** `EntityManager::setTenant()` only updated `TenantContext`; UnitOfWork flushes opened transactions without `set_config`, so every INSERT/UPDATE on an RLS table was rejected (`new row violates row-level security policy`). The connection now keeps the active tenant and re-activates it at the start of every outermost transaction; `resetForRequest()` clears it, so no tenant bleeds into the next request of a long-running worker.
- `CompositeCursorPage::buildWhereFragment()` reused named placeholders across OR branches — rejected by MySQL native prepares (`HY093`); a partial cursor left placeholders unbound; qualified columns produced invalid placeholder names. Every occurrence now has its own placeholder and incomplete cursors are rejected.
- `ReadModelQuery::cursorPaginate()` joined per-column `>` comparisons with AND (rows skipped on ties) and ignored DESC; it now reuses the keyset expansion with the ORDER BY directions.

### Changed
- `DatabaseConnection::clearTenant()` added; `setTenantId()` defers activation to the next transaction for transaction-scoped strategies.
- `EntityManager` and `AbstractRepository` no longer store unused dependencies; constructor signatures are unchanged (explicit `@phpstan-ignore` with rationale).
- `ReadModelQuery::cursorPaginate()`: `$cursorColumns` narrows the ORDER BY columns; directions come from the ORDER BY.
- PHPStan level 5 is clean without a baseline file (the Devkit's `devkit.php` has no baseline key).

### Added
- Real-database test matrix: identical suites on SQLite (always), PostgreSQL and MySQL (opt-in through `ORM_TEST_*` variables, skipped otherwise). The RLS test applies the DDL generated by `SchemaManager` and runs as a non-owner role; advisory locks are tested with two real sessions.
- `devkit.php` (KaririCode Devkit overrides) and `.gitignore`.

### Tests
- 166 tests, 351 assertions with the three databases; 28 skipped when no server is configured.
- Mutation-checked: removing the tenant fix fails the RLS test; reusing a placeholder fails only on MySQL.

### Known limitations
- PHPStan level 6 still reports ~90 findings (mostly array value types).
- `SchemaManager` RLS policies assume a `tenant_id` column and the `app.current_tenant` setting.
- Devkit migration: run `kcode migrate` to drop the tool `require-dev` entries and root configs.

## [4.6.0] — 2026-09-29

Validated with PHP 8.4.23, PHPUnit 11.5 and PHPStan 2 (earlier releases were never executed).

### Security
- **Cursor pagination oracle.** `AbstractRepository::paginate()` and `ReadModelQuery::cursorPaginate()` used every key of the client-controlled cursor as a WHERE column, letting a forged cursor compare arbitrary, even unexposed, columns. Cursor columns now come from the server; only values are read from the cursor, always bound.
- **Tenant literal.** `TenantStrategy::tenantWhereClause()` returned the tenant id interpolated with quote doubling, which is unsafe on MySQL's default `sql_mode`. Replaced by `tenantWhereFragment()` returning a parameterized `SqlFragment`.
- `QueryBuilder` rejects unmapped column names that are not plain identifiers.
- Connection errors redact `user`/`password` from the DSN; `ConnectionConfig` marks the password `#[\SensitiveParameter]` and hides it from `var_dump()`.

### Fixed
- **Silent data loss:** `flush()` detached every entity (even when nothing changed); a second change + flush was never written (ADR-014).
- Behaviors and `preUpdate`/`postUpdate` ran on every managed entity; now only on dirty ones (no write amplification or spurious version bumps).
- A failed COMMIT was masked by an unconditional `rollBack()` in 8 call sites.
- `acquireAdvisoryLock()` ignored a failed acquisition (now `TransactionException` 9154).
- MySQL advisory locks leaked across requests in long-running workers; now released at the end of the outermost transaction.
- `reconnect()` inside a transaction silently discarded it (now 9156).
- Tenant strategy (Connection) and dialect (MigrationRepository, SchemaManager) defaulted to PostgreSQL for every driver; now follow the PDO driver.
- `#[Column]`/`#[Id]` without `type:` ignored the PHP type, breaking `DateTimeImmutable`, `array` and `int` properties; the type is now inferred.
- Enum converters are registered on `extract()` as well as `hydrate()`; an uninitialized DB-generated identity extracts as NULL.
- A `TypeError` during hydration was reported as "property not writable"; it is now a type-conversion error naming the property.
- `ReadModelQuery`: `orWhere()` conditions bypassed the cursor predicate (`a OR b AND cursor`).
- 119 section markers corrupted by the 4.5.0 normalization script were restored to the original 78/77-column convention.

### Changed — BREAKING
- `TenantStrategy`: `tenantWhereClause(): ?string` → `tenantWhereFragment(): ?SqlFragment`; new `releaseAdvisoryLocks()`.
- `Migration::up()/down()` and all services receive `Contract\DatabaseConnection`; `execute()` returns `int`.
- `Column::$type` is `?string` (null = inferred).
- After a failed flush the IdentityMap is cleared; reload entities before retrying.
- Under strict SemVer these changes call for a major version. `composer.json` no longer pins `version`, so the release tag is the maintainer's decision.

### Added
- `Contract\DatabaseConnection` (ADR-013), `Mapping\PropertyTypeResolver`, `MetadataRegistry::register()`.
- `phpstan.neon` (level 5) with a documented baseline; ADR-013 and ADR-014.

### Tests
- Before: 3 test files did not compile; 121 tests → 27 errors, 2 failures. Now: 133 tests, 280 assertions, green.
- Real-SQLite integration suites: persistence lifecycle (7), read-model cursors (3), migrations (7).
- Mutation-checked: reintroducing the WHERE-precedence, post-flush reset and all-entities-behavior bugs each fails a test.
- Fixed tests that passed vacuously or did not test what their names claim.

### Known limitations
- PHPStan level 6 reports ~90 findings (mostly missing array value types).
- Baseline: 3 dead constructor dependencies (`EntityManager::$metadata`, `$hydrator`, `AbstractRepository::$connection`); removing them breaks public constructors.
- PostgreSQL RLS and MySQL `GET_LOCK` paths are verified by review only — no PostgreSQL/MySQL server in the test environment.

# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Changed

- `#[Entity]` on a class that does not implement `KaririCode\ORM\Contract\Entity` is refused when the metadata is read (`MappingException::notAnEntity()`, 5210); hydration already needed it.
- Type converters refuse arrays, objects and malformed dates (`HydrationException::valueNotConvertible()`, 5215; reported as 5212 with the entity and property while hydrating) instead of casting them; an unknown backed-enum value or a value of the wrong kind is 5214 instead of a `ValueError`.
- `CursorPage::decodeCursor()` refuses a cursor that is not a column→value map (`InvalidCursorException`); `CompositeCursorPage::decodeCursor()` returns `[]` for it.
- `RepositoryFactory` refuses a class named like a convention repository that does not extend `AbstractRepository` (5312).
- `QueryLogger::log()` documents positional bindings (`array<int|string, mixed>`), which `Connection` already passed.
- `ReadModelHydrator` drops a class template none of its methods used; `GenericRepository` is generic over its entity.
- `Session::flush()` documents `QueryException` (a failed statement; the transaction is rolled back) next to `TransactionException`, which is now documented for a failed COMMIT only.

### Fixed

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

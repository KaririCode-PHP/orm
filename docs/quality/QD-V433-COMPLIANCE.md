# QD-V433 — kariricode/orm compliance record

- **Status: PARTIAL** — every automated gate of §29.1 runs in CI and passes at the Spec's threshold, mutation testing included, and the integration suite also runs against PostgreSQL 16 and MariaDB 10.11; docblocks (G2), named arguments (§30) and the ARFA conformance suite are in place (§6); the open items 4–6 and the findings 7–11 of §5 remain
- **Date:** 2026-12-06
- **Component:** kariricode/orm 4.8.1 + Unreleased; kariricode/contract ^2.11 (2.12.0 locked)
- **Standards:** KaririCode Spec V4.3.3 §29 (gates) and §32 (supply chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 1
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Supersedes the gate rows of [QD-V433-GAP-ANALYSIS](QD-V433-GAP-ANALYSIS.md) (2026-10-04), which stays as the record of the import.

## 1. Gates (§29.1)

Measured locally on PHP 8.4 with pcov and KaririCode Devkit 1.3.1 (the toolchain pinned in `devkit.php`), and in CI by `composer check`, `composer security` and `composer sbom`; the CI `databases` job runs the integration suite against PostgreSQL 16 and MariaDB 10.11.

| Gate | Command | Threshold | Result |
|---|---|---|---|
| Code style | `composer cs-check` | PER-CS 2.0, 0 files to fix | pass |
| PHPStan | `composer phpstan` | level max, strict and PHPUnit rules, cognitive complexity ≤ 15, `src` and `tests` | 0 errors (was 268 at max on `src` alone, without the extra rules) |
| Psalm | `composer psalm` | error level 1 | 0 errors (439 when first run) |
| Complexity (§13) | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 | 15 accepted breaches in `tools/complexity-baseline.json`, unchanged by the fixes of §3 (30 violations when first run) |
| Tests | `composer test` | OK | 558 tests, 3554 assertions: unit 299, integration 223 (50 skipped without PostgreSQL/MySQL DSNs), regression 6, conformance 30 |
| Mutation | `composer mutation` | MSI ≥ 80, covered MSI ≥ 80 | **MSI 90.2%** (3070 mutants: 2757 killed, 9 errored or timed out, 300 escaped; 4 syntax errors not counted), 5.0.0; in CI the same (run 47723546329); the floor in `infection.json5` is 80 |
| Security | `composer security` | valid manifest and lock, no advisories, no secrets | pass; secret scan 0 findings, self-test ok |
| SBOM | `composer sbom` | CycloneDX 1.5 | 5 runtime components (kariricode/contract, kariricode/exception, psr/clock, psr/log, psr/simple-cache), 112 development components marked `excluded`; CI keeps it as an artifact |

The 50 cases that need a real server (RLS on PostgreSQL; advisory locks, the UTC session, the migration lock, sequence ids, the schema and single-table round trips, the persistence scenarios and the read-model cursor on both; WHERE-based tenancy on MySQL) run where `ORM_TEST_PGSQL_*` and `ORM_TEST_MYSQL_*` are set (README). In CI the `databases` job starts PostgreSQL 16 and MariaDB 10.11 as service containers pinned by digest, creates the application role RLS applies to, and runs the integration suite with `--fail-on-skipped`: 223 tests, 806 assertions, none skipped (run 47723546329).

Infection mutates only the lines the suites run (its default, without `--with-uncovered`), so its "mutation code coverage" reads 100%. Line coverage under pcov is 83.2% of `src` (3031 of 3641 lines); most of the rest is the PostgreSQL and MySQL code (tenant strategies, advisory locks, their dialect paths), which the `databases` job runs without measuring coverage and Infection does not mutate.

## 2. Accepted complexity breaches

All 15 are parameter counts of public API, each with its reason in `tools/complexity-baseline.json`: the constructors of Session, UnitOfWork, AbstractRepository, GenericRepository and RepositoryFactory (their collaborators, passed with named arguments), of the readonly ClassMetadata, ColumnMetadata, RelationMetadata, TableDiff, ColumnDiff and CursorPage, of the `#[Column]` and `#[Relation]` attributes, and `AuditableBehavior::buildAuditInsert()` and `EntityGenerator::generateEntity()`. No cyclomatic or nesting breach remains.

## 3. Behaviour changed by the gate work

Refusals that replace silent casts or PHP errors, each covered by a test:

| Case | Before | After |
|---|---|---|
| An array or object reaches a type converter | `(int) [1] === 1`, or an Error | `HydrationException` 5215 (5212 with the entity and property during hydration) |
| A malformed date in a `datetime_immutable` column | `DateMalformedStringException` | 5215 |
| Unknown backed-enum value, or a value of the wrong kind | `ValueError` / `TypeError` | `HydrationException` 5214 |
| `#[Entity]` on a class that does not implement `Contract\Entity` | `TypeError` at the first hydrate | `MappingException` 5210 when the metadata is read |
| A cursor that is not a column→value map | returned as is (`CursorPage`), a `TypeError` later | `InvalidCursorException` (`CompositeCursorPage::decodeCursor()` returns `[]`) |
| Composite id in the second-level cache and the relation loader | keyed by the string `Array` | keyed by serialization |
| Composite id in the audit row | `Array` | JSON |
| A class named like a convention repository that does not extend AbstractRepository | instantiated, then a TypeError | `RepositoryException` 5312 |
| `#[Relation(type: Relation::HAS_MANY …)]` and the other documented types (`has_one`, `has_many`, `belongs_to`, `many_to_many`) in eager loading | `MappingException` "Relation type 'has_many' is not supported": the loader read only `hasOne`, `hasMany`, `belongsTo`, `belongsToMany` | loaded; the camelCase spellings stay as aliases |
| An audited UPDATE on SQLite | the audit INSERT called `NOW()`, which SQLite lacks, and failed the flush | `created_at` computed in PHP and bound, like the soft-delete stamp |
| `#[Auditable(withActor: false)]` | `:audit_actor` bound although the statement does not name it: PDO refused the INSERT | bound only with the actor column |
| `QueryBuilder::where('u.email', …)` and `whereIn()` on a table-qualified name | placeholder `:u.email_0`, not a valid PDO parameter name | `:u_email_0` |
| `QueryBuilder::orderBy()` with a column taken from a request | written into the SQL as given: SQL injection | resolved like a WHERE column; anything but a property or a plain identifier is `QueryDefinitionException` 5227 |
| `find($id)` under the MySQL (WHERE-based) strategy | no tenant predicate: a known id read another tenant's row | the predicate applies to every read of a tenant-scoped entity (`rlsEnabled`), `find()` included |
| Reads of a global entity (no tenant column) while a tenant is active, MySQL strategy | the predicate was added to every entity: unknown column `tenant_id` | global entities carry no predicate |
| `#[Embedded]` columns on INSERT and UPDATE (unit of work, bulk insert and upsert) | left out: NOT NULL failure or silent loss | written and compared; an all-NULL nullable object reads back as null |
| A change to an entity `RelationLoader` loaded | not flushed: the entity was in the IdentityMap but not tracked | tracked through `RelationLoader::withUnitOfWork()` (Session wiring) |
| Loading a migration `MigrationGenerator` wrote | fatal error: `up(Connection …)` against `up(DatabaseConnection …)` | loads and runs |
| The audit table `MigrationGenerator` creates | columns the audit INSERT does not use, and none of three it does | `AuditableBehavior`'s DDL |
| `SchemaComparator` on datetime, bigint, boolean, jsonb and numeric columns | mapped to TEXT: proposed `ALTER COLUMN … TYPE TEXT` | the dialects map the TypeRegistry keys |
| A loaded `#[Entity(readOnly: true)]` entity changed in memory | written by the next flush | skipped by the dirty check: never written |

## 4. Mutation testing — where the escaped mutants are

From 67% (1493 mutants, 490 escaped) to 88.8% (1871 mutants): SQLite tests of what one flush writes (each statement's SQL and bindings, callbacks, listeners, outbox, rollback), of BulkOperator, Connection, ReadModelQuery, eager loading and the dialects, field-by-field mapping tests, and exact-SQL QueryBuilder tests. Code that only produced equivalent mutants was simplified (redundant conditions, an unreachable throw, triplicated query logging). The fixes of §3 and their tests brought the count to 2019 mutants at 88.2%, ADR-018 (every mapping option applied, with its tests) to 3005 at 89.7%, and ADR-019 and ADR-020 to 3070 at 90.2% (5.0.0, 2026-12-06).

| File | Escaped / mutants |
|---|---|
| Relation/RelationLoader.php | 42 / 253 |
| UnitOfWork/RelationCascade.php | 23 / 97 |
| UnitOfWork/UnitOfWork.php | 23 / 310 |
| Connection/Connection.php | 19 / 136 |
| Repository/AbstractRepository.php | 17 / 116 |
| Schema/SchemaComparator.php | 15 / 95 |
| Hydration/ReadonlyHydrator.php | 13 / 94 |
| Mapping/AttributeReader.php | 13 / 230 |
| the other files | 135 / 1739 |

Part of what escapes is equivalent by construction: `array_values()` over arrays whose keys are never read, a version initial value that is always overwritten, PDO options SQLite ignores, and the `pgsql`/`mysql` tenant-strategy arms, which need those servers.

## 5. Open items

| # | Item | Closes when |
|---|---|---|
| 1 | Mutation MSI 67% < 80% | closed 2026-12-06: 88.8%, floor 80 |
| 2 | PostgreSQL and MySQL cases do not run in CI | closed 2026-12-06: the `databases` job, PostgreSQL 16 and MariaDB 10.11, none skipped |
| 3 | Docblocks C1–C5 (§17), named arguments at call sites (§30) and the ARFA conformance suite | closed 2026-12-06: 138 of 138 types, 148 of 148 calls, `ArfaConformanceTest` (§6) |
| 4 | Exceptions extend SPL classes with contract families, not kariricode/exception's family bases with a code table | closed 2026-12-06 (ADR-019): each exception extends the kariricode/exception base of its family and carries an `OrmCode` case (prefix ORM, block 5200–5399), checked against `ErrorCodeTable` and the registry |
| 5 | PSR ports (cache, log, events, clock), a `DI\ServiceProvider`, the overlap with kariricode/database | closed 2026-12-06 (ADR-020): PSR-20 clock, PSR-3 logger and PSR-16 caches behind the ORM's ports, PSR-14 through the publisher's closure, `OrmServiceProvider`; the boundary with kariricode/database decided, the `DatabaseConnection` adapter left until the DBAL offers an after-commit callback and per-transaction tenant activation |
| 6 | G3: independent review | a second reviewer signs off |
| 7 | Mapping read but not applied: `#[Discriminator]`, `#[Id(strategy: 'sequence')]`, `#[PostLoad]` and `Behavior::onPostLoad()`, `#[Cacheable(ttl)]` and `CacheRegion::$maxItems`, `#[Index]`, `#[Relation]` `fetch`, `cascade` and the polymorphic options | closed 2026-12-06 (ADR-018): every option is applied; `#[Discriminator]` maps Single Table Inheritance (SPEC-001 §3.4) |
| 8 | Second-level cache: nothing in the ORM reads or invalidates `EntityCache`; the application drives it | closed 2026-12-06 (ADR-018): the cache stores rows, `find()` reads through it, the unit of work evicts after the outermost commit and `BulkOperator` evicts the class |
| 9 | Schema tooling: `SchemaComparator` and `EntityGenerator` read `information_schema`, which SQLite lacks and which on MySQL names the database where the mapping says `public`; embedded columns are not compared | closed 2026-12-06 (ADR-018): the Dialect's catalog queries on PostgreSQL, MySQL and SQLite, embedded columns and indexes compared, migrations in the Dialect's DDL with primary keys |
| 10 | `DomainEventPublisher::flushAndPublish()`: the flush drains every written aggregate into the outbox, so a drainer that asks those aggregates afterwards gets nothing | closed 2026-12-06 (ADR-018): `DomainEventPublisher` is a flush listener publishing the events the flush wrote, after the outermost commit; `flushAndPublish()` is removed |
| 11 | `DateTimeImmutableConverter` writes wall-clock time without an offset (store UTC); `MigrationGenerator` versions are `Ymd_His`, so two generations in one second collide; `MigrationExecutor` takes no migration lock | closed 2026-12-06: values are stored as UTC (the converter converts, sessions run in UTC, MySQL `DATETIME(6)`); versions `Ymd_His_u`, never overwritten (5297); a session lock per run (5291) |

## 6. Documentation (G2), named arguments (§30) and the conformance suite (2026-12-06)

Every type docblock in `src` (138 of 138) states the five comment criteria of §17: the domain role (C1), preconditions (C2), thread-safety, side effects (C3), an example (C4) and references (C5). Each was written against the code, not the earlier text, and the earlier text was wrong in places; what changed:

- Corrected claims: the second-level cache is in-process, not PSR-16, and no ORM component invalidates it; `SecondLevelCache` takes the TTL from its `CacheRegion`; `#[Entity(rlsEnabled)]` sets `app.current_tenant` through the strategy, not `rls.tenant_id`; `TenantConnectionFactory` joins a caller's transaction without a savepoint; `OutboxWriter` has no DDL in `MigrationGenerator`; `FlushListenerRegistry::deregister()` removes every registration of the instance; `CompositeCursorPage` serves `ReadModelQuery`, not `AbstractRepository::paginate()`; `DateTimeImmutableConverter` does not convert to UTC; `EntityGenerator` detects row security through `pg_class`; classes that do not exist (`DeferredLoader`, `MorphClassRegistry`, `EmbeddedEntityMapper`, `NullQueryLogger`, `SoftDeleteScope`, `TenantWhereScope`) are no longer cited; marketing claims ("3–5× faster", "no other PHP ORM") are gone.
- What the code does not do is stated where it applies and collected as open items 7–11 of §5. The verification also found the defects fixed the same day (§3 rows from `orderBy()` on).
- References use the current ADR-001…017 and SPEC-001 sections; the 4.x references used the original repository's ADR numbering, whose numbers now name other decisions (or none).

All 148 calls with three or more arguments name them (§30); `sprintf()` and its kin, and dynamic calls, are exempt, as in the other components.

`tests/Conformance/ArfaConformanceTest` runs the rules the other components check, adapted to the ORM (23 tests): no `jsonSerialize()`, `toArray()` or magic accessors; no hooks on readonly classes; enums pure unless their value crosses a boundary (`RelationLoadMode` names the attribute's strings); no tautological openers; concrete classes final; one class-like per file and strict types in `src` and `tests` (the inline test fixtures moved to their own files); no vague names or zero-argument accessors; contracts are interfaces; no mutable static state, no duck typing, inheritance depth ≤ 2; the root configs, the committed lock and the pinned toolchain; the cited documents and ADRs exist; and §17 and §30 as above. `ExceptionConformanceTest` keeps §8.4 and the codes, now read from the AST, and `SectionMarkerTest` the 72-character markers.


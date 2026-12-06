# QD-V433 — kariricode/orm compliance record

- **Status: PARTIAL** — every automated gate of §29.1 runs in CI and passes at the Spec's threshold, mutation testing included (88.8%), and the integration suite also runs against PostgreSQL 16 and MariaDB 10.11; the open items 3–6 of §5 remain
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
| Complexity (§13) | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 | 693 methods within budget; 15 accepted breaches in `tools/complexity-baseline.json` (30 violations when first run) |
| Tests | `composer test` | OK | 325 tests, 932 assertions: unit 203, integration 112 (30 skipped without PostgreSQL/MySQL DSNs), regression 6, conformance 4 |
| Mutation | `composer mutation` | MSI ≥ 80, covered MSI ≥ 80 | **MSI 88.8%** (1871 mutants: 1654 killed, 8 errored or timed out, 209 escaped); the floor in `infection.json5` is 80 |
| Security | `composer security` | valid manifest and lock, no advisories, no secrets | pass; secret scan 0 findings, self-test ok |
| SBOM | `composer sbom` | CycloneDX 1.5 | 1 runtime component, 115 development components marked `excluded`; CI keeps it as an artifact |

The 30 cases that need a real server (RLS on PostgreSQL; advisory locks, the persistence scenarios and the read-model cursor on both) run where `ORM_TEST_PGSQL_*` and `ORM_TEST_MYSQL_*` are set (README). In CI the `databases` job starts PostgreSQL 16 and MariaDB 10.11 as service containers pinned by digest, creates the application role RLS applies to, and runs the integration suite with `--fail-on-skipped`: 112 tests, 359 assertions, none skipped.

Infection mutates only the lines the suites run (its default, without `--with-uncovered`), so its "mutation code coverage" reads 100%. Line coverage under pcov is 73.0% of `src` (2072 of 2838 lines); most of the rest is the PostgreSQL and MySQL code (tenant strategies, advisory locks, their dialect paths), which the `databases` job runs without measuring coverage and Infection does not mutate.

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

## 4. Mutation testing — where the escaped mutants are

From 67% (1493 mutants, 490 escaped) to 88.8%: SQLite tests of what one flush writes (each statement's SQL and bindings, callbacks, listeners, outbox, rollback), of BulkOperator, Connection, ReadModelQuery, eager loading and the dialects, field-by-field mapping tests, and exact-SQL QueryBuilder tests. Code that only produced equivalent mutants was simplified (redundant conditions, an unreachable throw, triplicated query logging). The new coverage also brought new mutants (1871 in all).

| File | Escaped / mutants |
|---|---|
| Migration/MigrationGenerator.php | 16 / 35 |
| Hydration/ReadonlyHydrator.php | 14 / 43 |
| ReadModel/ReadModelHydrator.php | 14 / 29 |
| Schema/SchemaComparator.php | 13 / 38 |
| Pagination/CompositeCursorPage.php | 12 / 61 |
| Repository/AbstractRepository.php | 12 / 64 |
| Cache/SecondLevelCache.php | 11 / 30 |
| Relation/RelationLoader.php | 11 / 75 |
| the other files | 106 / 1496 |

Part of what escapes is equivalent by construction: `array_values()` over arrays whose keys are never read, a version initial value that is always overwritten, PDO options SQLite ignores, and the `pgsql`/`mysql` tenant-strategy arms, which need those servers.

## 5. Open items

| # | Item | Closes when |
|---|---|---|
| 1 | Mutation MSI 67% < 80% | closed 2026-12-06: 88.8%, floor 80 |
| 2 | PostgreSQL and MySQL cases do not run in CI | closed 2026-12-06: the `databases` job, PostgreSQL 16 and MariaDB 10.11, none skipped |
| 3 | Docblocks C1–C5 (§17), named arguments at call sites (§30) and the ARFA conformance suite | the conformance suite of the other components runs here (gap analysis) |
| 4 | Exceptions extend SPL classes with contract families, not kariricode/exception's family bases with a code table | an ADR and the migration to kariricode/exception |
| 5 | PSR ports (cache, log, events, clock), a `DI\ServiceProvider`, the overlap with kariricode/database | the gap analysis items are decided |
| 6 | G3: independent review | a second reviewer signs off |

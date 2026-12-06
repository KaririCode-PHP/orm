# QD-V433 — kariricode/orm compliance record

- **Status: PARTIAL** — every automated gate of §29.1 runs in CI and passes at the Spec's threshold except mutation testing, held at the measured 67% (target 80%)
- **Date:** 2026-12-06
- **Component:** kariricode/orm 4.8.1 + Unreleased; kariricode/contract ^2.11 (2.12.0 locked)
- **Standards:** KaririCode Spec V4.3.3 §29 (gates) and §32 (supply chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 1
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Supersedes the gate rows of [QD-V433-GAP-ANALYSIS](QD-V433-GAP-ANALYSIS.md) (2026-10-04), which stays as the record of the import.

## 1. Gates (§29.1)

Measured locally on PHP 8.4 with pcov and KaririCode Devkit 1.3.1 (the toolchain pinned in `devkit.php`), and in CI by `composer check`, `composer security` and `composer sbom`.

| Gate | Command | Threshold | Result |
|---|---|---|---|
| Code style | `composer cs-check` | PER-CS 2.0, 0 files to fix | pass |
| PHPStan | `composer phpstan` | level max, strict and PHPUnit rules, cognitive complexity ≤ 15, `src` and `tests` | 0 errors (was 268 at max on `src` alone, without the extra rules) |
| Psalm | `composer psalm` | error level 1 | 0 errors (439 when first run) |
| Complexity (§13) | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 | 693 methods within budget; 15 accepted breaches in `tools/complexity-baseline.json` (30 violations when first run) |
| Tests | `composer test` | OK | 213 tests, 528 assertions: unit 150, integration 53 (30 skipped without PostgreSQL/MySQL DSNs), regression 6, conformance 4 |
| Mutation | `composer mutation` | MSI ≥ 80, covered MSI ≥ 80 | **MSI 67%** (1493 mutants, 998 killed, 490 escaped); the floor in `infection.json5` is 67 |
| Security | `composer security` | valid manifest and lock, no advisories, no secrets | pass; secret scan 0 findings, self-test ok |
| SBOM | `composer sbom` | CycloneDX 1.5 | 1 runtime component, 115 development components marked `excluded`; CI keeps it as an artifact |

The PostgreSQL and MySQL cases (RLS, advisory locks, MySQL tenancy, the read-model cursor on both) run where `ORM_TEST_PGSQL_*` and `ORM_TEST_MYSQL_*` are set (README); CI has no database services yet.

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

## 4. Mutation testing — where the escaped mutants are

| File | Escaped / mutants |
|---|---|
| UnitOfWork/UnitOfWork.php | 83 / 190 |
| Bulk/BulkOperator.php | 43 / 81 |
| Connection/Connection.php | 43 / 97 |
| Mapping/AttributeReader.php | 38 / 93 |
| ReadModel/ReadModelQuery.php | 34 / 123 |
| Query/QueryBuilder.php | 26 / 73 |
| Relation/RelationLoader.php | 19 / 37 |
| Repository/AbstractRepository.php | 19 / 58 |
| the other files | 185 / 741 |

About 200 more mutants have to be killed to reach 80%.

## 5. Open items

| # | Item | Closes when |
|---|---|---|
| 1 | Mutation MSI 67% < 80% | the floor in `infection.json5` reaches 80 |
| 2 | PostgreSQL and MySQL cases do not run in CI | CI runs them against service containers |
| 3 | Docblocks C1–C5 (§17), named arguments at call sites (§30) and the ARFA conformance suite | the conformance suite of the other components runs here (gap analysis) |
| 4 | Exceptions extend SPL classes with contract families, not kariricode/exception's family bases with a code table | an ADR and the migration to kariricode/exception |
| 5 | PSR ports (cache, log, events, clock), a `DI\ServiceProvider`, the overlap with kariricode/database | the gap analysis items are decided |
| 6 | G3: independent review | a second reviewer signs off |

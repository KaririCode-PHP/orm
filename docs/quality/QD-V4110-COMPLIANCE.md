# QD-V4110-COMPLIANCE: kariricode/orm

Quality record of version 8.3.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`2b9f3e2b0`](https://github.com/KaririCode-PHP/orm/commit/2b9f3e2b00760c8ff09f3730572d64e7a58c6c40),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 541 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 1,167 methods within the budgets, 15 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 240 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | orm-hydrate: 80,497,016 opcache (-7.34%), 61,801,332 jit (-6.82%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 898 tests, 8,387 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 97.50% (4,522 of 4,638), domain 98.14% (4,009 of 4,085); branches: 96.50% (3,554 of 3,683), domain 96.38% (3,223 of 3,344); counted on a copy of `src/` in which the 149 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist (a lower bound: 5 tests that Xdebug cannot follow in a useful time left out of the branch count) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 86%, 4,664 mutants, 613 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 42 tests, 3,970 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 114 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 229 run, 4 illustrative | pass |

Complexity accepts 15 legacy breaches (§13.2), listed in `tools/complexity-baseline.json`:

- `Session::__construct` (parameters): The session's collaborators (connection, unit of work, identity map, repositories, tenant context, relation loader), injected so an application or a test can replace any of them.
- `UnitOfWork::__construct` (parameters): The flush pipeline's collaborators: connection, metadata, identity map, hydrator, snapshot comparer, outbox writer, behaviors and flush listeners, each one replaceable.
- `AbstractRepository::__construct` (parameters): The collaborators every repository shares, passed by RepositoryFactory with named arguments; application repositories extend this class, so the signature is public API (ADR-003).
- `GenericRepository::__construct` (parameters): AbstractRepository's collaborators plus the entity class it serves.
- `RepositoryFactory::__construct` (parameters): The collaborators it hands to every repository it builds (AbstractRepository::__construct).
- `ClassMetadata::__construct` (parameters): Readonly mapping of one entity, built once per class by AttributeReader with named arguments; a parameter object would only move the nineteen fields (QD-V433 open items).
- `ColumnMetadata::__construct` (parameters): Readonly mapping of one column, built by AttributeReader with named arguments.
- `RelationMetadata::__construct` (parameters): Readonly mapping of one relation, built by AttributeReader with named arguments.
- `Column::__construct` (parameters): PHP attribute: #[Column(...)] is configured with named arguments, and every argument is optional but the type; splitting it would break every mapped entity.
- `Relation::__construct` (parameters): PHP attribute: #[Relation(...)] is configured with named arguments; splitting it would break every mapped relation.
- `CursorPage::__construct` (parameters): Readonly page value (items, limit, hasMore, nextCursor, total), built by fromOverfetch() with named arguments.
- `TableDiff::__construct` (parameters): Readonly schema diff of one table, built by SchemaComparator with named arguments.
- `ColumnDiff::__construct` (parameters): Readonly schema diff of one column (name, change, from/to type, nullability and default), built with named arguments.
- `AuditableBehavior::buildAuditInsert` (parameters): Public API called with named arguments by UnitOfWork: the audit attribute, the metadata, the identity, the change map and the actor are independent inputs.
- `EntityGenerator::generateEntity` (parameters): Public API: table plus four optional arguments with defaults (schema, namespace, directory, class name).

## Reproduction

[CI run 52427027868](https://github.com/KaririCode-PHP/orm/actions/runs/52427027868) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`6a27e062d63e2efc5d7b0e251ceb40dd9dda157b`. The reviewer is an AI agent (Claude) that wrote
one of the changes, the condition that keeps `ReadModelQuery::withCache()` out of a transaction (the
coordinating agent read it), and the wording of the corrections it asked for, and none of the others.
Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | Earlier reviews compared the README, the changelog, SECURITY.md, the specification and the docblocks with the code, the last of them at commit 4154de3, and that acceptance stands. This review read the whole code difference since 8.2.1 and the one later commit, which changes documents, the accepted version of kariricode/exception and the tools, and read the 8.3.0 section of the changelog as a user who upgrades. With the corrections of this review the README and ADR-008 also name the cursors that 8.3.0 refuses and 8.2.1 accepted. |
| G3: a manual review for P0 issues | Accepted, no P0 | With the corrections of this review no critical defect is known at this commit. 14,300 random requests of two tenants on the same tables, with reads, writes, relations and forged entities, never showed or changed a row of the other tenant. 1,300 walks through pages of a random order and size gave every row once, and 26,000 forged cursors gave a page or an InvalidCursorException, never a warning of PHP. |
| G4: the declared levels have evidence | Accepted | The earlier review compared the ASVS table in SECURITY.md with the code and its tests, and no row has changed since. This review read seven of its rows again, V2.3.3, V8.2.2, V8.4.1, V14.2.2, V15.3.5, V16.2.5 and V16.5.1, with the tests they name, and corrected one that said more than the code does about bool values. The fail-closed tests and the conformance tests, which check the declaration of ARFA 1.3 level 1 and ASVS 5.0 level 2, passed. |

The decision covers the commits after that revision as well: they add 2 corrections of documents in the reviewer's own words and this record,
and change nothing else.

This review ran on PHP 8.4.21 from the command line with SQLite; the behaviour on PostgreSQL, MySQL and MariaDB is tested by CI. Static analysis, coverage, mutation tests and instruction counts are those of CI too. Read models and direct calls of the connection add no tenant condition of their own, so an application sets that boundary itself, as the README says. Five follow-up points, all older than this release, are kept in a public issue. One correction of the code was written by the reviewer: inside a transaction `ReadModelQuery::withCache()` neither reads nor fills the query cache, and the test `ReadModelQuerySqliteTest::aTransactionNeitherReadsNorFillsTheCache` fails without it.

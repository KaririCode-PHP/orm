# Contributing to KaririCode ORM

Part of the KaririCode Framework. Contributions follow **ARFA 1.3 (Level 1)**
and the **KaririCode Specification** bundled with the pinned DevKit.
A pull request is mergeable only when the applicable gates pass, including
`composer check` and `kcode spec:check`.

## Requirements

- PHP 8.4+ with pdo_sqlite, and Composer 2
- [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`):
  the release that [ci.yml](.github/workflows/ci.yml) pins by version and
  SHA-256; pcov or Xdebug for mutation testing
- Optional: PostgreSQL 16 and MySQL/MariaDB for the real-database cases
  (README, "Running the Tests")

There is no `require-dev`, no Docker and no Makefile: kcode installs the
toolchain pinned in `devkit.php` into `.kcode/` and runs it with the configs
committed at the root (ADR-017).

```bash
git clone https://github.com/KaririCode-PHP/orm.git
cd orm
composer install     # the runtime, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
composer check       # cs-check, phpstan, psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan, fail-closed tests
```

## Quality Gates

| Gate | Command | Must report |
|---|---|---|
| Tests | `composer test` (`kcode test --testsuite=Unit` for one suite) | OK; the PostgreSQL and MySQL cases are skipped without their DSNs |
| Conformance | `composer test-conformance` | OK |
| PHPStan, level max, strict and PHPUnit rules, cognitive complexity ≤ 15, `src` and `tests` | `composer phpstan` | `[OK] No errors` |
| Psalm, error level 1 | `composer psalm` | `No errors found!` |
| PER Coding Style | `composer cs-check` (`composer cs-fix` to apply) | 0 files to fix |
| Complexity (§13) | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4; `tools/complexity-baseline.json` may only shrink |
| Mutation testing | `composer mutation` | MSI and covered MSI ≥ 80% (`infection.json5`); a change that adds code adds the tests that kill its mutants |
| Security | `composer security` | valid manifest and lock, no advisories in either lock, no secrets |
| Fail-closed suite: hostile input and faults end in a refusal | `kcode test --group=fail-closed`, the last step of `composer security` | OK, at least one test |
| SBOM | `composer sbom` | CycloneDX 1.5 written to `sbom.cdx.json` |

## Code Standards

1. `declare(strict_types=1)` in every file; one class, interface, enum or
   trait per file; section markers of 72 characters from `//`.
2. Concrete classes are `final`; metadata and values are `readonly`.
3. No duck typing, no getters without logic (public readonly properties
   instead), no Manager/Helper/Util names (ADR-016).
4. Every exception carries a code from block 5200–5399, implements
   `Exception\OrmException` and one kariricode/contract family, and is built
   by a named factory; messages never echo stored or input values (E-047).
5. Values of unknown type are not parked in variables: rows and bindings go
   through typed helpers (Psalm level 1).
6. Calls with three or more arguments name them (Spec V4.11.0 §30), and every
   type's docblock states the five comment criteria (§17): role,
   preconditions, thread-safety, side effects, an example and references;
   `ArfaConformanceTest` checks both. Methods take at most four parameters,
   or the breach is listed in the baseline with its reason.

## Testing

- Every behaviour change comes with a test; every bug fix with a regression
  test that fails on the previous code.
- The suites run on SQLite in memory; CI also runs the integration suite
  against PostgreSQL 16 and MariaDB 10.11, where a skipped case fails the
  run. Run them locally with the DSNs of the README before pushing changes
  to SQL generation, tenancy or locking.

## Architecture Decisions

Read `docs/adr/` before structural changes. New decisions get an ADR named
`ADR-NNN-title.md`.

## Pull Request Process

1. Branch from `main`.
2. Write the failing test first.
3. Implement, then run `composer check`.
4. Add an entry under `[Unreleased]` in `CHANGELOG.md`.

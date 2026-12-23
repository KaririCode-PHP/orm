# QD-V480-COMPLIANCE: kariricode/orm

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `5e5c72b2335f2ede5219c06f3595304a5b2bbb5e`
(2026-12-23), [run 51345330493](https://github.com/KaririCode-PHP/orm/actions/runs/51345330493), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 8.2.1; its release adds only documentation to that revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 480 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 1165 methods within the §13 budgets of the Specification 4.8.1; 15 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 240 file(s) in 286 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | orm-hydrate 86,871,127 (opcache) and 66,325,992 (jit) instructions per steady pass of 1,000 rows hydrated and extracted, 0.00% and 0.00% of v8.2.0 on the same build of PHP 8.4.28, whose baseline is the committed one (local run; ADR-022) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 706 tests, 7788 assertions, 90 skipped, which need a server; the integration suite runs them: 353 tests, 5358 assertions on PostgreSQL 16 and MariaDB 10.11, and 5354 on PostgreSQL 16 and MySQL 8.4 | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 85%, mutation code coverage 100%, 576 escaped | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (8 passed, 0 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 3 examples: 0 passed, 0 failed, 3 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty. Complexity accepts 15 legacy breach(es) of the §13 budgets, listed in `tools/complexity-baseline.json` (§13.2).

The 706 tests also pass with kariricode/console 7.0.0 in a local run
(PHP 8.4.28), with PHPStan and Psalm: the lock CI installs has 6.1.0.

## Reproduction

CI repeats every row above but the instruction counts on each push to `main`
and on each pull request
([run 51345330493](https://github.com/KaririCode-PHP/orm/actions/runs/51345330493)).
CI does not install Valgrind: `composer perf-cachegrind` runs where it is
installed, against the baseline in `tools/quality/devkit-instructions.json`
(PHP 8.4.28, OPcache with and without the JIT; ADR-022).

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.
- The coverage floors of §19.5: CI does not publish a coverage report.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |

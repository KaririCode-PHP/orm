# ADR-017: Gates through KaririCode Devkit, with the root configs

**Status:** Accepted; amended 2026-12-02 (KaririCode Devkit 1.3.1) and 2026-12-06 (every gate of §29.1)
**Date:** 2026-11-27
**Authors:** Walmir Silva

## Context

4.8.1 shipped PHPUnit and PHPStan (level 5) in `require-dev`, without a lock file, a CI workflow or the other gates of Spec V4.3.3 §29.1; QD-V433 lists those gaps. The ecosystem installs its toolchain with KaririCode Devkit, which runs a component's committed configs (`'root_configs' => true`).

## Decision

- `require-dev` is removed. `devkit.php` pins PHPUnit 11.5.56, PHPStan 2.3.7, Psalm 6.19.1 and PHP-CS-Fixer 3.95.27; kcode installs them into `.kcode/vendor/` and runs `phpunit.xml.dist`, `phpstan.neon` and the new `.php-cs-fixer.dist.php`.
- Code style joins the gates: PER-CS 2.0, applied once to the 27 files that differed (formatting only; the suite and PHPStan stay green).
- `composer.lock` is committed with the runtime only, kariricode/contract 2.12.0; `composer security` validates the manifest and audits the lock and the toolchain.
- CI runs `composer cs-check` and `composer check` (PHPStan, the suites, security) through kcode 1.2.1, pinned by version and SHA-256, on pushes to `main` and on pull requests.
- PHPStan stays at level 5 until the 268 errors at max are fixed; Psalm, mutation and the complexity budgets are not wired yet. Each is an open item of QD-V433, not a passing gate.

Amended 2026-12-02: CI pins kcode 1.3.1 by version and SHA-256. The
PHPUnit config is `phpunit.xml.dist`, the name the other components use,
so a local `phpunit.xml` can override it; `.phpunit.result.cache`, which
was committed, is ignored. The tool versions pinned in `devkit.php` do not
change.

Amended 2026-12-06: every gate of §29.1 is wired. `devkit.php` adds
phpstan-strict-rules 2.1.2, phpstan-phpunit 2.1.4, Infection 0.35.10 and
tomasvotruba/cognitive-complexity 1.2.0. PHPStan runs at level max on
`src` and `tests` with the strict and PHPUnit rules and cognitive
complexity <= 15; Psalm runs at error level 1 (`psalm.xml`); `kcode
complexity` checks the §13 budgets against `tools/complexity-baseline.json`,
which lists each accepted breach with its reason and may only shrink;
Infection (`infection.json5`) runs on the unit, integration and regression
suites with its floor at the MSI measured that day, 67%, which only rises
until it reaches the 80% of §29.1. The same day the new tests raised the
MSI to 88.8% and the floor to 80. `composer check` runs them all, `composer security`
adds the secret scan and its self-test, and `composer sbom` writes a
CycloneDX 1.5 document that CI keeps as an artifact. CI also runs the
suites on PHP 8.5 with the lowest dependencies.

## Consequences

- The ORM has a reproducible toolchain, a lock file and CI for the first time.
- It does not meet §29.1 yet; the gap analysis says by how much.
- Since 2026-12-06 every gate runs in CI and passes at §29.1's thresholds,
  mutation included (88.8%, floor 80; QD-V433-COMPLIANCE.md), and a
  `databases` job runs the integration suite against PostgreSQL 16 and
  MariaDB 10.11 service containers. After the docblock work and its fixes
  the same day the MSI is 88.2% over 2019 mutants.

# ORM ASVS L2 migration candidate evidence

> This record was written while the move to ASVS level 2 was prepared, on the revisions it
> names. It is history: the change is released in 8.3.0, and
> [QD-V4110-COMPLIANCE](QD-V4110-COMPLIANCE.md) holds the gates and the decisions of the release.

This is a local migration record, not an admission or a release certification.
The reviewed starting revision is PR #38 at
`85d25bbfbe8f31610ee5fb41595342f57df29770`. The candidate changes no runtime
source or dependency version. The committed runtime lock's metadata was
refreshed with `composer update --lock --no-install` for the ASVS declaration;
no package changed. The existing `devkit.lock`, complexity ceilings, historical
accepted breaches, instruction baseline and tolerance are unchanged.

The approved Specification 4.10.3 §22 requires ASVS level 2 for ORM. The
historical Specification 4.8.1 declaration is not silently upgraded: this
record concerns the scoped ASVS requirement correction and the existing
first-party E-099 migration. See [SECURITY.md](../../SECURITY.md) for the
control-to-test map and trust boundaries. A component declaration is not an
application ASVS certificate.

## Local verification

PHP 8.4.29; admitted DevKit 1.14.2 PHAR SHA-256:
`e327eee05cedd853e5a043468ea4ba194b322067cb03e8df3648e28e92eba637`.
The existing governed CI pin is 1.14.0; the current supplementary local
verification uses 1.14.2 from the released PHAR. The official agent skill and
command catalog were loaded before the checks.

| Check | Result | Evidence |
|---|---|---|
| `composer validate --strict` | PASS | Manifest valid, lock synchronized |
| `kcode spec:check` | PASS | 7 passed, one historical-spec version warning, zero failures |
| `kcode perf:audit` | PASS | 240 files, zero findings |
| `kcode complexity src tools/complexity-baseline.json` | PASS | 1,165 methods; 15 previously accepted breaches unchanged |
| `kcode cs:fix --check` | PASS | 482 files, zero changes |
| `kcode run phpstan analyse` (root config) | PASS | No errors |
| `kcode run psalm --no-cache --show-info=false --threads=1` | PASS | No errors, 99.9647% type inference; the default parallel invocation could not create a local IPC socket. Only execution parallelism changed; the root analysis configuration is unchanged. |
| `kcode test` | PASS with environmental skips | 711 tests, 7,793 assertions, 93 server-required skips; hosted integration runs must validate those separately |
| `kcode test --group=fail-closed` | PASS | 54 tests, 2,119 assertions, no skips |
| `kcode docs:lint` | PASS | 52 files, zero issues |
| `kcode docs:references` | PASS | No reference issues |
| `kcode docs:examples:run` | PASS with no runnable examples | Three explicitly illustrative examples, zero executable failures |
| `composer security` | PASS | No advisory in either lock, zero secret findings, secret-scan self-test passed |
| `composer sbom` | PASS | CycloneDX: 118 unique components, 224 dependency edges, zero unresolved requirements |
| Hosted quality and integration, mutation, fresh coverage, absolute instruction lane | NOT_RUN | Candidate-specific evidence remains required |
| Independent G6 | NOT_RUN | Owner policy, six pinned security providers and exact-revision evidence verification must close before a release |
| G2/G3 human review and admission | OPEN | Do not represent CI or this local record as approval |

Before this candidate, [run 52034244325](https://github.com/KaririCode-PHP/orm/actions/runs/52034244325)
failed only the specification declaration step because ASVS level 1 is below
level 2. The same prior run passed the PHP 8.5 lowest-dependency job and both
actual database integration jobs (PostgreSQL 16 with MariaDB 10.11 or MySQL
8.4). These results are prior-revision evidence, not a substitute for the
candidate's new hosted CI.

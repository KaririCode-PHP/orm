# Security Policy — kariricode/orm

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, with a component-scoped level 2
alignment required by KaririCode Specification 4.10.3 §22. The declared
level is in `extra.kariricode.asvs` in `composer.json`; G6 admission is a
separate exact-revision decision (§24).

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Reporting a vulnerability

E-mail [security@kariricode.org](mailto:security@kariricode.org) with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities.

## Supported versions

Start with the [latest stable release](https://github.com/KaririCode-PHP/orm/releases/latest)
when reporting a suspected issue. The v8.2.1 release is published; a tag
alone does not establish a maintenance commitment. Older lines receive
security fixes only when explicitly listed as maintained in release notices.
Report older affected versions if known; that is not a backport commitment.

## Threat Model

**Assets:** database rows and tenant identifiers; entity state and snapshots;
transaction outcome, migration locks and outbox events; connection credentials;
query bindings and telemetry; the integrity of source and locked dependencies.

**Actors:** application developers and database operators (trusted configuration
and deployment), an authenticated application consumer (untrusted input), an
ORM worker in a long-lived process, and the database server across a separate
trust boundary. Mapping attributes, raw SQL and repository specifications are
trusted application code, never supplied by a consumer. Consumer values cross
into query bindings, cursors and hydration; authenticated tenant context crosses
from the application into the ORM. The ORM does not authenticate a consumer or
decide which business objects and fields that consumer may access.

| Threat | Component control | Residual risk / application boundary | ASVS |
|---|---|---|---|
| Tampering: query values or identifiers | Bound parameter values; explicit identifier validation in the query builder; order columns selected by the server | Use parameterized repository SQL; raw fragments and mapping declarations remain trusted code | V1.2.4, V2.2.1 |
| Tampering: malformed cursor or stored values | Cursor parsing expects a column-to-value map; conversion rejects unsupported shapes, invalid dates and enum values | Application validates domain ranges, cross-field constraints and cursor authorization; base64 is encoding, not authentication | V2.2.1, V15.3.5 |
| Elevation of privilege: cross-tenant reads and writes | PostgreSQL transaction-local tenant scope with RLS; MySQL/SQLite WHERE scope; missing context and mismatched ownership refused; tenant-scoped cache mappings rejected | Authenticate the tenant, use a database identity without RLS bypass, deploy the generated policies, enforce business object and field permissions | V8.2.2, V8.4.1 |
| Tampering: lost concurrent update or partially committed workflow | Versioned updates detect stale rows; transaction boundaries are preserved; an aborted transaction rejects further statements until rolled back | Map versioned entities and enclose business work in a transaction; coordinate application-specific availability and locking rules | V2.3.3, V2.3.4, V16.5.3 |
| Denial of service / repudiation: lost database connection | Quarantine a lost connection; report an unknown outcome rather than treating a potentially committed statement as failed | Application reconciles the outcome before retrying an external effect and sets database resource budgets | V16.5.2, V16.5.3 |
| Information disclosure: bindings, diagnostics and cache | Default query logger records SQL text, duration and binding count, not binding contents; conversion failures do not echo the rejected value; tenant-scoped cache mapping is refused | Use trusted SQL without embedded sensitive literals, redact custom logs and do not expose internal exceptions to consumers; set retention and cache policy for other sensitive entities | V14.2.2, V16.2.5, V16.5.1 |
| Supply-chain tampering | Committed and audited locks, pinned CI tools and CycloneDX inventory | Maintain an application's independent inventory, review advisories and publish only admitted signed releases | V15.1.2 |

## ASVS 5.0 requirement map

ASVS verifies applications. The following map identifies the relevant control
contributions of the library and their concrete tests, not a certification of
an application. Authentication, sessions, application authorization decisions,
transport configuration, frontend and HTTP policy, deployment and operational
logging are integration responsibilities outside this library. The application
also defines input semantics, consumption limits, data classification, privacy,
retention, incident response and risk-based remediation. The official source
is [OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | Verified component contribution | Remaining application responsibility | Evidence |
|---|---|---|---|---|
| V1.2.4 | 1 | Parameter placeholders are unique; query names are validated; cursor columns derive from ORDER BY | Use bindings in trusted repository code | `CompositeCursorFragmentTest::everyPlaceholderIsUniqueAndDirectionIsHonoured`, `QueryBuilderSqlTest::anOrderByColumnMustBeAPlainIdentifier`, `QueryBuilderSqlTest::anUnmappedNameMustBeAPlainIdentifier`, `PersistenceLifecycleTestCase::forgedCursorCannotQueryArbitraryColumns` |
| V2.2.1 | 1 | Reject malformed cursor maps and unsupported hydration types | Validate all business input, ranges and relationships | `CursorPageTest::decodeThrowsOnMalformedCursor`, `CursorDecodingTest::cursorPageRefusesAnythingButAMap`, `CursorDecodingTest::compositeCursorPageRefusesWhatIsNotASortKey`, `CompositeCursorFragmentTest::cursorMissingAnOrderByColumnIsRejected`, `ScalarGuardTest::arraysAreRefusedOnTheWayIn`, `ScalarGuardTest::malformedDateIsRefused`, `ScalarGuardTest::backedEnumRefusesValuesOfTheWrongKind` |
| V2.3.3 | 2 | Work cannot commit after the database aborted its transaction; no effects are published by an aborted commit | Establish the business transaction boundary | `AbortedTransactionTest::nothingThatTheWorkWritesAfterADeadlockStays`, `AbortedTransactionTest::aCommitOfWhatTheDatabaseGaveUpIsRefused`, `PostgreSqlAbortedTransactionTest::aCommitThatWouldRollBackIsRefused` |
| V2.3.4 | 2 | Versioned updates reject stale writes | Map entities requiring optimistic locking, and enforce quantities/availability in business rules | `OptimisticLockTest::flushThrowsOptimisticLockExceptionWhenRowCountIsZero`, `PersistenceLifecycleTestCase::optimisticLockUsesHydratedVersion` |
| V8.2.2 | 1 | A tenant-scoped row outside the active tenant is not returned by id | Enforce per-object permission beyond tenant membership | `WhereTenantIsolationTestCase::anotherTenantsRowIsNotFoundByItsId` |
| V8.4.1 | 2 | Enforce tenant scope on reads and writes, lazy references and reused workers; require trusted tenant context | Supply authenticated context, apply RLS and use non-bypass database roles | `WhereTenantIsolationTestCase::aTenantScopedReadWithoutATenantFailsClosed`, `WhereTenantIsolationTestCase::aWarmIdentityMapStillRequiresAnActiveTenant`, `WhereTenantIsolationTestCase::anInsertCannotChooseItsTenant`, `WhereTenantIsolationTestCase::forgedOwnerCannotDeleteAnotherTenantsRow`, `PostgreSqlRowLevelSecurityTest::writesAndReadsAreIsolatedPerTenant`, `PostgreSqlRowLevelSecurityTest::writeForAnotherTenantIsRejectedByThePolicy`, `MigrationGeneratorTest::generateEmitsRlsStatements` |
| V14.2.2 | 2 | Reject cacheable tenant-scoped entities | Apply data-classification-specific cache policies to other data | `AttributeReaderTest::aTenantScopedEntityCannotBeCacheable` |
| V15.1.2 | 2 | Committed project and toolchain locks plus SBOM generation | Maintain the deployment inventory and approved repositories | `kcode sbom`; verify the CI SBOM artifact against the exact revision |
| V15.3.5 | 2 | Converters reject unsupported non-scalar types rather than silently casting them | Enforce application-specific types and strict comparisons | `ScalarGuardTest::scalarRefusesStringable`, `ScalarGuardTest::arraysAreRefusedOnTheWayIn`, `ScalarGuardTest::backedEnumRefusesValuesOfTheWrongKind` |
| V16.2.5 | 2 | Default query logger omits binding values | Redact sensitive SQL literals and custom log records; protect log storage | `ApplicationLogQueryLoggerTest::aStatementIsADebugRecordWithoutItsValues` |
| V16.5.1 | 2 | Conversion exception reports the failure without exposing the rejected value | Return generic consumer-facing errors, never internal exceptions or SQL | `ScalarGuardTest::arraysAreRefusedOnTheWayIn` |
| V16.5.2 | 2 | Lost database connection is quarantined and outcome is not fabricated | Reconcile unknown outcomes and plan retry/resource policies | `LostConnectionTest::aLossThatNoTextNamesLeavesTheResultUnknown`, `PostgreSqlLostConnectionTest::theResultOfAStatementWhoseConnectionEndedIsUnknown` |
| V16.5.3 | 2 | Further statements after abort are refused until rollback | Treat exceptions as rejected business operations | `AbortedTransactionTest::everyStatementIsRefusedUntilTheRollback`, `AbortedTransactionTest::aCommitOfWhatTheDatabaseGaveUpIsRefused` |

### Fail-closed and admission evidence

Run `kcode test --group=fail-closed` with the locked runtime, using in-memory
SQLite and the existing controlled failure doubles. This selects negative
identifier/cursor/hydration/tenant/cache/optimistic-lock and transaction-failure
checks plus the SQLite tenant-isolation fixture. The distinct hosted integration
suites run against the actual PostgreSQL, MariaDB and MySQL services. Neither
this map nor a successful `spec:check` establishes G6: admission requires all
six owner-selected and pinned security providers to complete on the exact
candidate, the independent evidence verification, and applicable tests.

## Supply Chain

- Runtime dependencies are declared and locked: `kariricode/contract` supplies
  shared interfaces; `kariricode/exception` supplies coded failures;
  `kariricode/console` supplies migration command integration; PSR clock,
  logging and cache interfaces define interoperability boundaries.
  `composer.lock` is committed and resolved from Packagist.
- `composer security` validates the manifest, audits the lock and the
  toolchain lock (`.kcode/composer.lock`) and scans the tree for secrets.
- `composer sbom` writes a CycloneDX 1.5 document; CI keeps it as an
  artifact.
- CI installs the version of kcode pinned by SHA-256 in the workflow and pins every action by
  its full commit SHA.

- Releases use signed tags after the applicable admission gates pass.

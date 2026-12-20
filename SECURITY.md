# Security Policy — kariricode/orm

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, level 1
(`extra.kariricode.asvs` in `composer.json`), KaririCode Specification V4.3.3
§8 and §32.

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
when reporting a suspected issue. The v8.1.2 release is published; a tag
alone does not establish a maintenance commitment. Older lines receive
security fixes only when explicitly listed as maintained in release notices.
Report older affected versions if known; that is not a backport commitment.

## Threat Model

The ORM turns entity changes into SQL and rows into entities. Mapping
attributes and repository code are trusted; values in entities, ids,
cursors and specifications may come from requests.

| Threat | Control |
|---|---|
| SQL injection through values | every value is a bound parameter, named or positional |
| SQL injection through identifiers | column names in queries and cursors must match `[A-Za-z_][A-Za-z0-9_]*` (optionally table-qualified), otherwise `QueryDefinitionException` 5227; cursor columns come from the server's ORDER BY, only values from the client |
| Forged cursors | a cursor that is not base64 JSON of a column→value map is refused (`InvalidCursorException`) |
| Cross-tenant reads | PostgreSQL RLS with a transaction-local tenant setting; MySQL and SQLite add a tenant WHERE fragment; a missing tenant context throws `TenancyException` |
| Lost updates | optimistic locking with `#[Version]`; a stale write throws `OptimisticLockException` |
| Data in messages and logs | exception messages name classes, properties and types, never stored or input values (E-047); `QueryLogger` implementations may redact bindings |
| Malformed stored data | converters refuse arrays, objects and unparsable dates (`HydrationException` 5215, reported as 5212 with the entity and property) |

## ASVS 5.0 requirement map

The target is level 1 (`extra.kariricode.asvs`); level 2 rows are listed
where the package already helps. ASVS verifies applications, so each row
names what the package does and what stays with the application; the
threat model above gives the reasoning. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V1.2.4 parameterized queries | 1 | every value is a bound parameter with a unique placeholder; column names in queries and cursors must be plain identifiers (5227); a forged cursor cannot name columns, which come from the server's ORDER BY | write repository SQL with bindings, never by concatenating request data | `testEveryPlaceholderIsUniqueAndDirectionIsHonoured`, `testAnOrderByColumnMustBeAPlainIdentifier`, `testAnUnmappedNameMustBeAPlainIdentifier`, `testForgedCursorCannotQueryArbitraryColumns` |
| V2.2.1 input validation | 1 | a cursor that is not base64 JSON of a column→value map is refused; converters refuse arrays, objects, unparsable dates and enum values of the wrong kind | — | `testDecodeThrowsOnMalformedCursor`, `testCursorPageRefusesAnythingButAMap`, `testArraysAreRefusedOnTheWayIn`, `testMalformedDateIsRefused`, `testBackedEnumRefusesValuesOfTheWrongKind` |
| V2.3.4 concurrent updates | 2 | optimistic locking with `#[Version]`: a stale write throws `OptimisticLockException` instead of overwriting | map entities that must not lose updates with `#[Version]` | `testFlushThrowsOptimisticLockExceptionWhenRowCountIsZero`, `testOptimisticLockUsesHydratedVersion` |
| V8.2.2 data-specific access | 1 | tenant-scoped entities are read only within the active tenant: another tenant's row is not found by its id | authorize access to each object beyond its tenant | `testAnotherTenantsRowIsNotFoundByItsId` |
| V8.4.1 cross-tenant controls | 2 | PostgreSQL row-level security with a transaction-local tenant setting; MySQL and SQLite add a tenant WHERE fragment; a tenant-scoped read without a tenant fails closed; tenant-scoped entities cannot be cacheable | set the tenant context from trusted data on every unit of work | `testATenantScopedReadWithoutATenantFailsClosed`, `testGenerateEmitsRlsStatements`, `testATenantScopedEntityCannotBeCacheable` |
| V15.1.2 SBOM | 2 | `composer.lock` committed; `composer sbom` writes CycloneDX 1.5; both locks audited (see Supply Chain) | keep the application's own inventory | `composer sbom` |
| V16.2.5 sensitive data in logs | 2 | a statement's debug record carries the SQL without its values; `QueryLogger` implementations may redact bindings | redact bindings in custom loggers | `testAStatementIsADebugRecordWithoutItsValues` |
| V16.5.1 generic error messages | 2 | messages name classes, properties and types, never stored or input values (E-047) | answer clients without exception messages | `ScalarGuardTest::testArraysAreRefusedOnTheWayIn` (the value is not echoed) |

## Supply Chain

- The only runtime dependency is `kariricode/contract`; `composer.lock` is
  committed, resolved from Packagist with a clean Composer home.
- `composer security` validates the manifest, audits the lock and the
  toolchain lock (`.kcode/composer.lock`) and scans the tree for secrets.
- `composer sbom` writes a CycloneDX 1.5 document; CI keeps it as an
  artifact.
- CI installs kcode 1.3.1 with a verified SHA-256 and pins every action by
  its full commit SHA.

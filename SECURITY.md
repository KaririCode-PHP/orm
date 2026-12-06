# Security Policy — kariricode/orm

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, level 1
(`extra.kariricode.asvs` in `composer.json`), KaririCode Specification V4.3.3
§8 and §32.

## Reporting a vulnerability

E-mail **walmir.silva@kariricode.org** with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities. The fix timeline is agreed per report.

## Supported Versions

| Version | Status |
|---|---|
| 4.8.x (main, not tagged yet) | Supported once tagged |
| Earlier tarballs (4.x before 4.8.1) | Not supported; error codes in 9000–9499 collided with other components |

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

## Supply Chain

- The only runtime dependency is `kariricode/contract`; `composer.lock` is
  committed, resolved from Packagist with a clean Composer home.
- `composer security` validates the manifest, audits the lock and the
  toolchain lock (`.kcode/composer.lock`) and scans the tree for secrets.
- `composer sbom` writes a CycloneDX 1.5 document; CI keeps it as an
  artifact.
- CI installs kcode 1.3.1 with a verified SHA-256 and pins every action by
  its full commit SHA.

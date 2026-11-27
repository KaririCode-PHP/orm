# KaririCode ORM — Deep Review Round 4 (v4.5.2)

Toolchain (real, not heuristic): PHP 8.4.23 static CLI, PHPUnit 11.5.56, PHPStan 2.x.

## Baseline measured (v4.5.1 as delivered)

- php -l: 3 test files did not compile (Attribute\Entity vs Contract\Entity name clash)
- PHPUnit: 121 tests, 27 errors, 2 failures, 1 config warning -> suite never passed
- PHPStan L5 src: 36 findings (no undefined-method errors)

## Findings

- [x] T-01 Test files import two classes as `Entity` (fatal). Aliased contract as EntityContract.
- [ ] T-02 27 errors: tests mock `final` Connection / MetadataRegistry (PHPUnit cannot double finals).
- [ ] T-03 phpunit.xml: `strictCoverage` attribute invalid in PHPUnit 11 schema.
- [ ] T-04 ReadonlyHydratorTest::testHydrateIgnoresMissingColumns -> HydrationException ($metadata).
- [ ] T-05 BehaviorRegistryTest timestampable: createdAt stays null.
- [ ] T-06 TypeConverterTest string converter: expects 'true', gets '1'.
- [ ] S-01 PHPStan: Connection.php:294 is_int() on string always false (dead logic).
- [ ] S-02 PHPStan: UnitOfWork $versionProp possibly undefined (conditions diverge).
- [ ] S-03 PHPStan: extractIdentity() declared non-null but callers null-check (contract mismatch).
- [ ] S-04 PHPStan: dead properties EntityManager::$metadata/$hydrator, AbstractRepository::$connection.
- [ ] S-05 MySqlTenantStrategy::tenantWhereClause() interpolation (B6 from round 1, never fixed).
- [ ] C-01 composer.json `version` field: Composer docs recommend omitting for VCS-tagged libraries.

## Final state (measured)

- php -l: all files compile
- PHPUnit: 133 tests, 280 assertions, 0 errors, 0 failures (was 121 → 27 errors, 2 failures)
- PHPStan L5: 0 errors with baseline of 3 documented dead constructor dependencies
- Mutation check: WHERE precedence, post-flush reset and all-entities-behavior bugs each caught
- All items T-01..T-06, S-01..S-05, C-01 closed; see CHANGELOG 4.6.0 for the full list

## Round 4.6.1 (real servers)

- PostgreSQL 16.15 + MariaDB 10.11.14 + SQLite: 166 tests, 351 assertions green; 28 skipped without servers
- Found only on real servers: RLS writes rejected (tenant not active in UoW transactions); MySQL HY093 on repeated placeholders
- PHPStan L5: 0 errors, baseline removed

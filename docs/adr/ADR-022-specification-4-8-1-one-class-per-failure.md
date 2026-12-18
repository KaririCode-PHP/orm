# ADR-022: Specification 4.8.1 — one class per failure, typed failure data, names of the domain, a hydration lane

**Status:** Accepted
**Date:** 2026-12-17
**Authors:** Walmir Silva

## Context

6.0.0 declared KaririCode Specification 4.6.0. Specification 4.8.1 asks of
each component:

- **§8.4 (E-073, E-074).** One final class per failure, built only by its
  named constructors, behind a private constructor that fixes the code; no
  named constructor takes its text from the caller; what a handler needs is
  typed data; rejected values stay out of messages (E-047).
- **§16.0.** A class is named for what it is in the domain.
- **§13.4 (E-078).** A component on the request path declares instruction
  lanes and keeps a baseline that `composer perf-cachegrind` checks.
- **§19.8 (E-091).** Tests carry `#[Test]` and no `test` prefix.

6.0.0 broke each of them:

- Ten classes carried several codes: `MappingException` 21,
  `QueryDefinitionException` 9, `MigrationException` 7,
  `TransactionException` 5, `HydrationException` 5, `SoftDeleteException` 3,
  and `EntityNotFoundException`, `RepositoryException`,
  `SpecificationException` and `TenancyException` 2 each. Every exception
  inherited the public constructor of its kariricode/exception base, so a
  caller could build one with any code and any text.
- No failure carried typed data, and seven named constructors took the
  driver's error text: `ConnectionException::connectionFailed()`,
  `TransactionException::commitFailed()` and `rollbackFailed()`,
  `TenancyException::rlsActivationFailed()`, and
  `MigrationException::executionFailed()`, `applyFailed()` and
  `revertFailed()`; three wrote it into the message.
- `Psr16EntityCache`, `Psr16QueryCache` and `PsrQueryLogger` named the
  standard they use, not what they are.
- ADR-021 planned to move `OptimisticLockException` to the Conflict base of
  kariricode/exception in 6.0.0; it kept the Runtime base.
- The request path had no instruction lane, and 447 tests had the `test`
  prefix.

## Decision

1. **One final class per code.** 58 classes replace the ten that carried
   several codes, one per `OrmCode` case, each with a private constructor
   that fixes its case and named constructors that state one rule each
   (SPEC-001 §13 lists them): `MissingIdPropertyException::on()`,
   `UnknownPropertyException::named()`, `CommitFailedException::byDatabase()`,
   `EntityNotFoundByIdException::forId()` and so on. The seven classes with
   one code keep their names and named constructors, behind a private
   constructor.
2. **An interface per block.** The names of the ten classes are interfaces
   that extend `OrmException` and that the classes of their block
   implement, so a `catch` of `MappingException` or
   `TransactionException` keeps taking what it took in 6.x. They are
   interfaces because each class extends the kariricode/exception base of
   its family.
3. **Typed failure data.** Each class keeps the values of its named
   constructor as `public private(set)` properties: `$class`, `$property`,
   `$column`, `$version`, `$lockKey`, `$id`, … A value the ORM refused keeps
   only its type (`$valueType`): `TypeConversionFailedException` and
   `InvalidSpecificationValueException`.
4. **No driver text.** The seven named constructors no longer take the
   driver's error; it stays the previous exception. The messages of
   `ConnectionException`, `MigrationApplyFailedException` and
   `MigrationRevertFailedException` no longer repeat it (E-047).
5. **Conflict.** `OptimisticLockException` extends `ConflictException`, the
   base of its family, as ADR-021 planned; a `catch` of `Runtime` still
   takes it.
6. **Names of the domain.** `Core\Cache\Psr16EntityCache` is
   `SharedEntityCache` and `Core\Cache\QueryCache\Psr16QueryCache` is
   `SharedQueryCache`, beside the in-process `SecondLevelCache` and
   `ArrayQueryCache`; `Core\Logging\PsrQueryLogger` is
   `ApplicationLogQueryLogger`, beside `InMemoryQueryLogger`, as
   kariricode/observability names the handler that writes to the
   application's log.
7. **A hydration lane.** `orm-hydrate` turns 1,000 rows per pass into
   entities with seven columns through `MetadataRegistry` and
   `ReadonlyHydrator`, reads every property and extracts each entity back
   into a row; it fails when the count of rows read back differs from the
   expected one. Baseline on PHP 8.4.28, instructions per steady pass:
   125,731,820 (OPcache) and 101,077,452 (JIT), in
   `tools/quality/devkit-instructions.json`.
8. **Loops that copy.** Devkit 1.9.0's `perf:audit` finds seven loops that
   spread an array into itself on each iteration (KC-PERF-007): the bindings
   of a bulk insert, upsert and update, the embedded columns of an
   extraction, the statements of a migration, and the conditions of a
   relation and of a find. Each collects its parts and merges them once.
9. **Tests.** 447 tests lose the `test` prefix and carry `#[Test]`;
   `ExceptionShapeTest` and `TestNamesTest` check §8.4 and §19.8;
   `ExceptionConformanceTest` checks that each class fixes one case.

## Sources

- KaririCode Specification 4.8.1 §8.4, §13.4, §16.0, §19.8, §32.3; errata
  E-047, E-073, E-074, E-078, E-091.
- ADR-019 (exceptions on kariricode/exception), ADR-021 (the Conflict of an
  optimistic lock).

## Consequences

- `new` on an exception fails outside its class; a handler reads the typed
  data instead of the message.
- A log of a failed connection, commit or migration finds the driver's
  error in the previous exception.
- The lane measures about 126,000 instructions per row for a hydration and
  an extraction of seven columns: ReflectionProperty lookups by a built
  key, `isVirtual()` and the converter lookup run once per column of every
  row. A hydration plan cached per class is the next step to lower it.
- 198 public types tagged `@api`, 58 more than in 6.0.0.

## Alternatives Considered

- **A minor release with the old constructors deprecated.** Rejected: no
  application depends on the package yet, and the renames break callers
  anyway.
- **Abstract classes per block.** Rejected: each class must extend the base
  of its family, and PHP has one parent.

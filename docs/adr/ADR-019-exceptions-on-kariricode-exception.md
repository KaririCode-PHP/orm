# ADR-019: Exceptions on kariricode/exception

**Status:** Accepted
**Date:** 2026-12-06
**Authors:** Walmir Silva

## Context

Since 4.7.0 (ADR-015) every ORM exception implements one kariricode/contract family, but each extends SPL's `\RuntimeException` directly and passes its code as a bare integer. QD-V433-COMPLIANCE §5 item 4 left the move to kariricode/exception open: that package gives one abstract base per family, error codes as an int-backed enum inside the block the ecosystem registry holds for the component, and messages that open with `[PREFIX_code]` with control characters neutralised. More than thirty KaririCode components already throw that way; the ORM and kariricode/database were the exceptions. kariricode/exception says the bases are optional, and the ORM was conformant without them.

The move changes what callers see (the SPL parent of two families, the message text, the exception constructors), so it belongs in the 5.0.0 major that ADR-018 opened, or it would wait for 6.0.0.

## Decision

The ORM's exceptions extend the kariricode/exception base of their family, and carry an `OrmCode` case:

| Family | Base | SPL parent | Exceptions |
|---|---|---|---|
| Runtime | `RuntimeException` | `\RuntimeException` | Connection, FlushListener, Hydration, Migration, OptimisticLock, Query, ReadOnly, Tenancy, Transaction |
| NotFound | `NotFoundException` | `\OutOfBoundsException` | EntityNotFound |
| Protocol | `ProtocolException` | `\UnexpectedValueException` | InvalidCursor |
| Configuration | `ConfigurationException` | `\InvalidArgumentException` | Mapping, Repository, SoftDelete |
| Validation | `ValidationException` | `\DomainException` | QueryDefinition, Specification |

- `OrmCode` is an int-backed enum implementing `ErrorCode`: prefix `ORM`, block 5200–5399 (the block CODE-BLOCKS.md already lists for the ORM), one case per factory, the values unchanged. `getCode()` returns the same numbers as 4.x; `$exception->errorCode` returns the case.
- Messages open with `[ORM_5202]`, and the base escapes control and bidirectional characters, so a message cannot forge a log line. The identifiers a request can supply (a property or a specification field name) go through the base's `quote()`, which also cuts them at 128 characters.
- The factories keep their names and signatures. `tests/Conformance` checks each exception's base, that each factory passes its own case, and `OrmCode` against `ErrorCodeTable` and against the registry shipped in the installed package.
- kariricode/exception becomes the ORM's second runtime dependency; it depends only on PHP and kariricode/contract.

## Sources

- kariricode/exception 2.0.3, README: "Using it is optional: implementing the contract families on your own classes stays conformant"; `RuntimeException` "extends SPL's \RuntimeException, the parent kariricode/contract suggests"; `CarriesErrorCode` formats `[%s_%s] %s` and neutralises C0 and C1 controls, DEL, U+2028/U+2029 and the bidirectional controls. https://github.com/KaririCode-PHP/exception
- kariricode/exception, CODE-BLOCKS.md: "5200–5399 | ORM | kariricode/orm | claimed"; "Codes are stable API. A retired code is never reused". https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
- KaririCode Spec V4.3.3 §8.4 (one contract family per exception, code sub-ranges) and E-047 (messages never echo input values).

## Consequences

- A `catch (\RuntimeException $e)` no longer catches the Configuration (MappingException, RepositoryException, SoftDeleteException) and Validation (QueryDefinitionException, SpecificationException) exceptions, whose SPL parents are now `\InvalidArgumentException` and `\DomainException`; catch `OrmException` or the contract family instead.
- Code that compares exception messages exactly sees the `[ORM_code]` prefix.
- After the 5.0.0 release, the registry row moves from claimed to released with the codes it lists.

# ADR-020: PSR ports, a service provider, and the boundary with kariricode/database

**Status:** Accepted
**Date:** 2026-12-06
**Authors:** Walmir Silva

## Context

QD-V433-COMPLIANCE §5 item 5 left three questions open, from the 4.8.0 gap analysis:

1. The ORM has its own ports for query logging (`QueryLogger`), the entity and read-model caches (`EntityCache`, `QueryCache`) and domain events (`DomainEventPublisher` takes a closure), and it read the current instant with `new DateTimeImmutable()` in the behaviors and the soft-delete stamp. kariricode/contract ADR-001 sets "PSR first": "cache between packages through PSR-16 (or PSR-6), events through PSR-14, logging PSR-3, container PSR-11, clock PSR-20", and the contract does not redeclare them. kariricode/logging provides a PSR-3 logger, kariricode/cache a PSR-16 bridge, kariricode/event-dispatcher a PSR-14 dispatcher; none of them could plug into the ORM without glue the application had to write.
2. No `DI\ServiceProvider` wired the ORM, so every application repeated the bootstrap of the Session docblock (fourteen objects).
3. kariricode/database is a DBAL (connections, drivers, middleware, platform SQL, read-only schema inspection) whose README says the ORM should depend on it, while the ORM has its own connection, dialects, schema tooling and migrations.

## Decision

### PSR at the seams, the ORM's ports inside

The ORM's ports stay: each says more than the PSR interface does (`EntityCache` keys rows by class and identity and invalidates a class or a region; `QueryLogger` receives the duration). Adapters connect them to the PSR interfaces, which become runtime dependencies (interface packages only):

| Concern | PSR | In the ORM |
|---|---|---|
| Clock | PSR-20 `ClockInterface` | Everything that reads the current instant takes one: `TimestampableBehavior`, `AuditableBehavior`, the soft-delete stamp (`UnitOfWork`), `MigrationGenerator`, `SecondLevelCache`, `ArrayQueryCache`; `UtcClock` by default |
| Logging | PSR-3 `LoggerInterface` | `PsrQueryLogger`: a debug record per statement (SQL, duration, binding count, never the values, E-047), a warning past a threshold |
| Cache | PSR-16 `CacheInterface` | `Psr16EntityCache` and `Psr16QueryCache`, for caches shared between processes |
| Events | PSR-14 `EventDispatcherInterface` | `DomainEventPublisher` already takes a closure: `new DomainEventPublisher($dispatcher->dispatch(...))`; no dependency is needed |

PSR-16 cannot delete a group of keys, and `clear()` would wipe a shared backend, so the PSR-16 caches put version tokens in their keys: invalidating a class, a region or the read-model cache writes a new token, and a token the backend lost is replaced by a new one, never read as an old value, so an eviction cannot bring stale rows back. Keys are hashed into PSR-16's portable form. The two clocks this release had added as closures (`MigrationGenerator`, `SecondLevelCache`) take the PSR-20 interface instead, before any release carried them.

### A service provider

`OrmServiceProvider` implements kariricode/contract's `DI\ServiceProvider` (ADR-005 of the contract) and binds the stack as singletons resolved on first use. It reads optional services by their PSR interfaces: a clock, a logger (the ORM's `QueryLogger` wins when bound), a PSR-16 cache for the second-level cache of `#[Cacheable]` entities, and a `UserContext`, which adds `BlameableBehavior`. A binding of the wrong type is `ServiceBindingException` (5361, family ContainerFailure).

**Amendment, 2026-12-22.** The provider gives a `Connection` that its first use opens, as a PHP 8.4 lazy ghost. The constructor connects, so building any service that needs the connection opened one: an application with its database away could not build a console command that it did not run, nor a controller whose request asks nothing of the database. The settings are still read when the connection is resolved, so a wrong binding or a malformed DSN is refused there; what waits is the network. When it fails, the caller gets the `ConnectionException` where it uses the connection, and the next use tries again. `new Connection()` connects at once, as before. `BulkOperator` and `MigrationExecutor` ask for the driver when they are built, which opens it.

### kariricode/database: the boundary now, the adapter later

The DBAL owns connectivity; the ORM owns mapping, the unit of work and the schema tooling that turns the mapping into DDL. The ORM's internals talk to one port, `DatabaseConnection` (ADR-013), so building the ORM on the DBAL means implementing that port over a DBAL connection, which adds a class and breaks nothing. It does not happen in 5.0.0, because the DBAL's `Connection` lacks two things the port promises: a callback after the outermost commit (ADR-018) and tenant activation inside each transaction for row-level security (ADR-007); and its schema support reads, while the ORM's writes DDL. The adapter follows when the DBAL offers both, through its middleware where it fits (its README names tenancy among them). Until then the ORM keeps its `Connection`, and an application that uses both opens two connections.

## Sources

- kariricode/contract ADR-001, rule 3 "PSR first": "cache between packages through PSR-16 (or PSR-6), events through PSR-14, logging PSR-3, container PSR-11, clock PSR-20. The contract does not redeclare them under other names." https://github.com/KaririCode-PHP/contract
- kariricode/contract ADR-005 §2: `BindableContainer` and `ServiceProvider`; "`register()` only binds; `boot()` runs after every provider has registered".
- PSR-16, Simple Cache: "Implementing libraries MUST support keys consisting of the characters A-Z, a-z, 0-9, _, and ." "in any order in UTF-8 encoding and a length of up to 64 characters", and `{}()/\@:` are reserved; with a null TTL a library "MAY use a configured default duration", else caches "forever"; `clear()` "Wipes clean the entire cache's keys". https://www.php-fig.org/psr/psr-16
- PSR-20, Clock: `ClockInterface::now()` "Returns the current time as a DateTimeImmutable Object". https://www.php-fig.org/psr/psr-20/
- PSR-3, Logger Interface. https://www.php-fig.org/psr/psr-3/
- PSR-14, Event Dispatcher. https://www.php-fig.org/psr/psr-14/
- kariricode/database 4.4.0, README: the DBAL that "ORM, DataFlow, Tenancy" should depend on, with "shared middleware (logging, profiling, tenancy)"; `Contract\Connection` (queries, transactions and savepoints, advisory locks, no after-commit callback) and `Contract\SchemaInspector` (list tables, columns, indexes, foreign keys). https://github.com/KaririCode-PHP/database

## Consequences

- psr/clock, psr/log and psr/simple-cache are runtime dependencies, beside kariricode/contract and kariricode/exception.
- A test fixes the time through one clock: the stamps, the audit rows, the migration versions and the TTLs follow it.
- A PSR-16 backend keeps the rows of invalidated tokens until they expire; the TTL bounds the memory they use.
- QD-V433-COMPLIANCE §5 item 5 closes with the adapter to kariricode/database recorded as follow-up work, not as a gap of 5.0.0.

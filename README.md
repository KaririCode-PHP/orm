# KaririCode ORM

[![CI](https://github.com/KaririCode-PHP/orm/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/orm/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/orm)](https://packagist.org/packages/kariricode/orm)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Data Mapper ORM with readonly entities, a Unit of Work with optimistic locking, tenancy and a transactional outbox.

Domain objects should not know about SQL, and yet every change has to reach the
database whole, without overwriting someone else's. This library maps plain PHP
classes to tables with attributes, tracks what you change and writes it in one
transaction. Use it for the write side of an application with orders, stock or
accounts, for a SaaS where each customer sees only its own rows, for list and
report screens over joins, or to publish an event only when the change behind
it was committed.

It works in any PHP 8.4 project, without a framework, on PostgreSQL, MySQL,
MariaDB or SQLite through PDO. SQLite in memory is enough to try it and to test
with it; row locks and the event relay need one of the server databases.

## Contents

- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Single table inheritance](#single-table-inheritance)
- [Repositories & specifications](#repositories--specifications)
- [Unit of Work semantics](#unit-of-work-semantics)
- [Multi-tenancy](#multi-tenancy)
- [Migrations from the console](#migrations-from-the-console)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

An entity is a class with attributes and one empty marker interface: no base class
and no generated proxy.
A `Session` gives you a repository per entity, remembers the objects you loaded
and, at `flush()`, writes in one transaction only what changed. Filters that must
never be forgotten, such as the tenant and the soft delete, are added by the
repository and not by each query. Screens that only read skip the tracking: they
use read models, plain objects filled from the SQL you write.

| You want to | Use | See |
|---|---|---|
| save an order and its lines as one change | the unit of work and cascades | [Usage](#usage) |
| stop two people from overwriting each other | a version column (optimistic lock) or a row lock | [Unit of Work semantics](#unit-of-work-semantics) |
| keep each customer's rows apart in shared tables | tenant-scoped entities, with row-level security on PostgreSQL | [Multi-tenancy](#multi-tenancy) |
| publish `order.placed` only if the order was committed | the transactional outbox and its relay | [Outbox rollout](docs/ORM-REVIEW.md#outbox-rollout) |
| page through a long list, or feed a dashboard | cursor pagination and read models | [Repositories & specifications](#repositories--specifications), [ADR-012](docs/adr/ADR-012-cqrs-read-models.md) |
| import or export many rows | bulk writes, `scan()` and `stream()` | [Writes and concurrency](docs/ORM-REVIEW.md#writes-and-concurrency) |
| store card, Pix and other payments in one table | single table inheritance | [Single table inheritance](#single-table-inheritance) |
| know who changed what, and when | timestamps, authorship and an audit table | [SPEC-001 §3.3](docs/spec/SPEC-001-orm.md#33-behaviors) |
| evolve the schema with the code | the migration commands and the schema comparison | [Migrations from the console](#migrations-from-the-console) |

**Boundaries.** The application authenticates the user and says which tenant is
active, delivers the outbox events to its broker, creates the outbox table and
runs the workers. For SQL without mapping, use
[`kariricode/database`](https://github.com/KaririCode-PHP/database), a DBAL with its own
connections: an application that uses both opens two
([ADR-020](docs/adr/ADR-020-ports-provider-and-the-dbal.md)). Documents,
key-value data and search belong to
[`kariricode/nosql`](https://github.com/KaririCode-PHP/nosql).

## Features

**Mapping**

- **Attributes on plain classes.** Column types are inferred from the PHP types;
  `readonly` properties, backed enums, JSON arrays, UUIDs, decimals kept as strings
  and UTC dates are converted both ways. You can register converters for your own types
  and declare an entity read-only. [SPEC-001 §3](docs/spec/SPEC-001-orm.md#3-entity-mapping)
- **Identifiers.** Assigned by you, generated by the database, taken from a
  sequence (PostgreSQL and MariaDB) or composite. [SPEC-001 §3.1](docs/spec/SPEC-001-orm.md#31-attributes)
- **Value objects.** Embedded as prefixed columns, or in one column with a
  comparator that knows when two of them are equal. [SPEC-001 §4.2](docs/spec/SPEC-001-orm.md#42-dirty-detection)
- **Relations.** One-to-one, one-to-many, many-to-one, many-to-many (read only)
  and polymorphic; lazy by default, eager or batch-loaded on request to avoid one query per
  row; persist and remove cascade where you ask. [SPEC-001 §8](docs/spec/SPEC-001-orm.md#8-relation-loading)
- **Hierarchies.** Several classes in one table, told apart by a column.
  [Single table inheritance](#single-table-inheritance)

**Writing**

- **Unit of work.** One transaction for each flush, minimal UPDATEs, writes
  ordered by dependency, and nested transactions through savepoints.
  [Unit of Work semantics](#unit-of-work-semantics)
- **Concurrency.** Optimistic lock by version; row locks with an optional skip of
  locked rows, on PostgreSQL and MySQL; advisory locks; and the replay of a whole
  transaction after a deadlock. [Writes and concurrency](docs/ORM-REVIEW.md#writes-and-concurrency)
- **Lost connections.** Outside a transaction, a statement that could not be sent is
  tried again on a new connection, within a limit you set. When the connection breaks
  after sending, the call fails and that connection refuses further use: the write
  may have run, and it is not repeated. [SPEC-001 §6.3](docs/spec/SPEC-001-orm.md#63-retry-policy)
- **Soft delete.** Deleted rows are hidden, listed, restored or removed for good.
  [ADR-010](docs/adr/ADR-010-soft-delete-semantics.md)
- **Hooks.** Lifecycle callbacks on the entity, behaviors for every entity
  (timestamps and authorship included) and listeners of each flush; an audit
  row for each UPDATE. [SPEC-001 §3.2](docs/spec/SPEC-001-orm.md#32-lifecycle-callbacks)
- **Bulk writes.** Insert, update, delete and upsert in chunks, without tracking,
  callbacks or behaviors. [SPEC-001 §12](docs/spec/SPEC-001-orm.md#12-bulk-operations)
- **Domain events.** Stored in the outbox table by the same transaction; a relay
  delivers them with backoff and dead letters, and a publisher hands them to
  listeners in the same process after the commit. [ADR-002](docs/adr/ADR-002-transactional-outbox.md)

**Reading**

- **Repositories.** Generic ones, or your own class with named queries, in SQL or
  through the query builder (raw SQL is refused for tenant-scoped entities); business
  rules as specification objects that combine with and, or and not.
  [Repositories & specifications](#repositories--specifications)
- **Global scopes.** Your own conditions added to the lists of the entities you
  choose. [ADR-009](docs/adr/ADR-009-pluggable-scopes.md)
- **Pagination and iteration.** Cursor pages; `stream()` and `scan()` to walk a large
  table without keeping its entities. [SPEC-001 §9](docs/spec/SPEC-001-orm.md#9-pagination)
- **Read models.** Joins, grouping and aggregates into typed objects that are never
  tracked, with an optional result cache. [ADR-012](docs/adr/ADR-012-cqrs-read-models.md)
- **Entity cache.** Rows of the entities you mark, in process memory or on a PSR-16
  cache shared by processes; off by default. [SPEC-001 §11](docs/spec/SPEC-001-orm.md#11-caching)

**Schema**

- **Migrations.** Four console commands: create an empty one, list the pending ones, apply
  them and revert the last.
  A lock keeps two deployments from migrating together on the server databases.
  [Migrations from the console](#migrations-from-the-console)
- **Generation from code.** Through the API, not a command: compare the mapping with
  the live tables, write the migration for the difference, or write entity
  stubs from an existing database. [SPEC-001 §10](docs/spec/SPEC-001-orm.md#10-schema--migration)

**Integration and operation**

| Need | Plugs in through | Without it |
|---|---|---|
| Container | `OrmServiceProvider`, for any `BindableContainer` of kariricode/contract | you build the objects, as in [Usage](#usage) |
| Clock | PSR-20 | UTC system time |
| Query log | PSR-3: SQL, duration and number of values, never the values | no log |
| Shared cache | PSR-16 | no second-level cache |
| Domain events in process | any closure, a PSR-14 dispatcher for example | the outbox alone |
| Metrics | a callback with operation and milliseconds, which can also flag a repeated SELECT | off |
| Long-running workers | `resetForRequest()` or `forTenant()`, which drop the tenant, the loaded objects and an open transaction | one process for each request, as in PHP-FPM |

The mapping can be compiled to a PHP file at build time
([Mapping and workers](docs/ORM-REVIEW.md#mapping-and-workers)), and an in-memory query log
lets a test count the statements ([SPEC-001 §6.1](docs/spec/SPEC-001-orm.md#61-connection)).

## Requirements

- PHP ^8.4 with PDO and the driver of your database: pdo_pgsql, pdo_mysql or pdo_sqlite
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.14.1
- [kariricode/exception](https://github.com/KaririCode-PHP/exception) ^3.0
- [kariricode/console](https://github.com/KaririCode-PHP/console) ^7.1, for the migration commands
- [psr/clock](https://packagist.org/packages/psr/clock) ^1.0
- [psr/log](https://packagist.org/packages/psr/log) ^3.0
- [psr/simple-cache](https://packagist.org/packages/psr/simple-cache) ^3.0

## Installation

```bash
composer require kariricode/orm
```

## Usage

A complete file: it needs only pdo_sqlite. Save it next to `vendor/` and run it;
it prints `Hello, world, version 1`.

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Session;

#[ORM\Entity(table: 'articles')]
final class Article implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;          // assigned by the database after the INSERT

    #[ORM\Version]
    public int $version = 0;          // incremented by every UPDATE

    public function __construct(
        #[ORM\Column] public string $title,
        #[ORM\Column] public readonly \DateTimeImmutable $writtenAt,
    ) {}
}

// The wiring that OrmServiceProvider does in an application with a container.
$connection  = new Connection(new ConnectionConfig(dsn: 'sqlite::memory:', username: '', password: ''));
$context     = new TenantContext();
$metadata    = new MetadataRegistry(new AttributeReader());
$hydrator    = new ReadonlyHydrator(new TypeRegistry());
$identityMap = new IdentityMap();
$unitOfWork  = new UnitOfWork(
    $connection, $metadata, $identityMap, $hydrator,
    new SnapshotComparer($hydrator), new OutboxWriter(), new BehaviorRegistry(),
);
$relations    = (new RelationLoader($metadata, $hydrator, $identityMap, $connection))->withUnitOfWork($unitOfWork);
$repositories = new RepositoryFactory(
    new TenantConnectionFactory($connection, $context), $metadata, $hydrator, $identityMap, $unitOfWork, $relations,
);
$session = new Session($connection, $unitOfWork, $identityMap, $repositories, $context, $relations);

$connection->execute(
    'CREATE TABLE articles (id INTEGER PRIMARY KEY, version INTEGER NOT NULL, title TEXT NOT NULL, written_at TEXT NOT NULL)',
);

$article = new Article('Hello', new \DateTimeImmutable('2026-01-15 09:00:00 UTC'));
$session->persist($article);
$session->flush();                    // INSERT: the article now has its id
assert($article->id === 1);

$article->title = 'Hello, world';
$session->flush();                    // UPDATE of title alone, WHERE id = 1 AND version = 0
assert($article->version === 1);

$session->clear();                    // forget the object: the next read comes from the database
$found = $session->getRepository(Article::class)->get(1);
assert($found instanceof Article && $found !== $article);

echo "{$found->title}, version {$found->version}\n";   // Hello, world, version 1
```

Column types are inferred from PHP types when `type:` is omitted (`DateTimeImmutable` → `datetime_immutable`, `array` → `json`, enums → their class).

In an application whose container implements kariricode/contract's
`BindableContainer`, `OrmServiceProvider` does this wiring, opens the connection
on first use and picks up the clock, logger and cache that are bound:

```php
// illustrative — $container is your application's; the DSN needs a PostgreSQL server
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Provider\OrmServiceProvider;
use KaririCode\ORM\Session;

(new OrmServiceProvider(static fn (): ConnectionConfig => new ConnectionConfig(
    dsn: 'pgsql:host=127.0.0.1;dbname=shop',
    username: 'app',
    password: (string) getenv('DATABASE_PASSWORD'),
)))->register($container);

$session = $container->get(Session::class);
```

## Single table inheritance

```php
// illustrative — $session is a Session connected to your database
#[ORM\Entity(table: 'payments')]
#[ORM\Discriminator(column: 'kind', map: ['card' => CardPayment::class, 'pix' => PixPayment::class])]
abstract class Payment implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    public function __construct(#[ORM\Column] public int $amount) {}
}

final class CardPayment extends Payment
{
    #[ORM\Column(name: 'card_last4')]
    public ?string $last4 = null;               // a subclass's column: nullable in the shared table
}

$session->getRepository(Payment::class)->findAll();      // CardPayment and PixPayment instances
$session->getRepository(PixPayment::class)->findAll();   // WHERE kind IN ('pix')
```

Subclasses take the root's table, soft delete and cache region; a row has one instance whichever class finds it (SPEC-001 §3.4).

## Repositories & specifications

```php
// illustrative — $session, the specifications and $request are your application's
$repo  = $session->getRepository(Article::class);
$items = $repo->findAll((new Published())->or(new Featured()));   // soft-delete and tenant filters still apply
$page  = $repo->paginate(null, limit: 20, cursor: $request->cursor);
```

## Unit of Work semantics

Entities stay managed after `flush()`; only entities with real changes are updated and stamped by behaviors. After a failed flush, the UoW and the identity map are cleared — reload before retrying (ADR-014).

`persist()` of an entity that has a row updates it. A nested `transactional()` writes what is pending before its savepoint, so you can handle its failure and go on: only its own work is undone. The entities are detached then, so read again those you still want to change; a change to the old instances is not written.

You can move a child by its foreign key, by its `belongs_to` or by the collection of a parent that cascades. The side that changed is written, in one flush even when the parent is new. Take the child out of the collection that it leaves as well, so the objects agree with the rows ([SPEC-001 §8.4](docs/spec/SPEC-001-orm.md#84-cascade-and-foreign-keys)).

An entity that was removed stays removed, although a relation may still hold it. `persist()` or `save()` gives it a new row, and so does a cascading relation that gains it after the flush. After a soft delete they write to the row that it still has, and it stays deleted until `restore()`. The cascade of a removal reaches the children that are still the parent's, and leaves one that you moved to another parent ([SPEC-001 §8.5](docs/spec/SPEC-001-orm.md#85-removed-entities)).

A database can end a transaction while the work goes on, as MySQL does on a deadlock. Then nothing more is sent in it and its commit fails, so the whole work has to be replayed. `retryTransaction()` does it when the work lets the deadlock through ([ADR-026](docs/adr/ADR-026-a-transaction-that-the-database-gave-up.md)).

See the [worker and upgrade guide](docs/ORM-REVIEW.md) and the [reproducible comparison with PDO and Doctrine](benchmarks/README.md).

## Multi-tenancy

| Database   | Isolation                        | Advisory locks                         |
|------------|----------------------------------|----------------------------------------|
| PostgreSQL | bound tenant ID and transaction-local RLS setting | `pg_advisory_xact_lock` |
| MySQL / MariaDB | bound tenant ID | `GET_LOCK`, released at transaction end |
| SQLite | bound tenant ID | no-op |

Map a string `tenant_id` for each `#[Entity(rlsEnabled: true)]` and resolve a tenant before accessing the repository. Configure PostgreSQL policies and a role subject to RLS. Scoped repositories reject raw queries. Independent read models and direct connection calls must enforce their own boundaries. Use one session and connection per concurrent request and call `resetForRequest()` on exit.

## Migrations from the console

In an application created by `kcli new`, run `kcli add orm` once. The
recipe writes `config/packages/orm.php`, registers the ORM commands with
the project's `bin/console`, and creates `database/migrations/` and `var/`.

Run these commands from the application root with KaririCode CLI 5.2.0 or
newer and KaririCode ORM 8.1.1 or newer.

```bash
kcli make:migration "Create the users table"
# Edit the generated file in database/migrations/ before applying it.
kcli migrate:status
kcli migrate --dry-run
kcli migrate
```

`migrate:status` lists pending migrations, and `migrate --dry-run` previews
their versions. Neither applies them or creates the migration history table.
`migrate` applies them in version order. Two migrations with the same version
are refused before anything runs.

`migrate:rollback` reverts the migration that was applied last, which after
the merge of a branch may not be the one with the highest version. Review its
`down()` operation before running:

```bash
kcli migrate:rollback
```

`kcli migrate --help` shows the project command's options. From another
directory, run `kcli --project=./my-app migrate:status`. Use only a trusted
project: the CLI executes its `bin/console`.

`DATABASE_URL`, `DATABASE_USER` and `DATABASE_PASSWORD` in `.env` choose the
database; with no `DATABASE_URL`, the recipe uses `var/app.sqlite`. Confirm
the target database before applying or reverting a migration. Without the
recipe, register `MigrationServiceProvider` after `OrmServiceProvider` and
add the commands from the container
([ADR-023](docs/adr/ADR-023-migration-commands-and-recipe.md)).

## Limits

**Mapping and queries**

- Mapping is by attributes only: entities carry the ORM's attributes, with no XML or YAML mapping ([ADR-001](docs/adr/ADR-001-attribute-only-mapping.md)).
- Pagination is by cursor: there is no jump to an arbitrary page N ([ADR-008](docs/adr/ADR-008-cursor-pagination.md)). `paginate()` and `scan()` need a single-column key. `ReadModelQuery::cursorPaginate()` needs `orderBy()`: without it the first page still returns a `nextCursor`, which the next call refuses with `CursorRequiresOrderByException`. Its columns must be `NOT NULL` and together unique, or rows are left out between pages. A cursor cannot follow an expression or an aggregate: it is refused when one comes before a column in the `ORDER BY`.
- A specification class used twice in one query needs a placeholder name for each value, such as `"min_{$this->cents}"`; one name for two values is refused (5332).
- The pivot rows of a many-to-many relation are read, never written ([SPEC-001 §8.3](docs/spec/SPEC-001-orm.md#83-supported-relation-types)).
- `find()` by id applies the tenant and the soft delete, not your global scopes, and the queries of a relation apply neither the scopes nor the soft delete. Do not use a scope as an access rule ([ADR-009](docs/adr/ADR-009-pluggable-scopes.md)).
- `OrmServiceProvider` builds the repositories with no global scope; to use scopes, bind your own `RepositoryFactory` after it.
- A cascading soft delete reads a lazy collection, but an `array` or a `has_one` that was not loaded holds nothing for it, and those rows stay ([ADR-010](docs/adr/ADR-010-soft-delete-semantics.md)).
- An entity whose `readonly` id the database generated cannot be persisted again after its removal: persist a new instance ([SPEC-001 §8.5](docs/spec/SPEC-001-orm.md#85-removed-entities)).
- A `readonly` foreign key takes one value: a relation that names another row later is refused (5211).
- Removing a parent that holds a new child fails with `OptimisticLockException` when the child has a `#[Version]` and an id that your application gives, and was never persisted. It looks the same as a child that another writer deleted. Take it out of the parent first ([SPEC-001 §8.5](docs/spec/SPEC-001-orm.md#85-removed-entities)).

**Concurrency and events**

- Optimistic locking does not retry: callers catch `OptimisticLockException` and retry with a fresh entity ([ADR-011](docs/adr/ADR-011-optimistic-locking.md)). It is a `Conflict` of kariricode/contract, so an edge answers 409 or ABORTED and a queue retries the job with backoff ([ADR-021](docs/adr/ADR-021-optimistic-lock-is-a-conflict.md)).
- SQLite stores a decimal as a float: 15 digits are kept, and `10.50` comes back as `10.5`. Keep larger amounts as an integer of cents there.
- On SQLite a row lock is refused, an advisory lock does nothing and always succeeds, and the outbox relay does not run.
- The relay delivers at least once: the receiver must discard repeated event ids. The ORM ships no DDL for the outbox table ([Outbox rollout](docs/ORM-REVIEW.md#outbox-rollout)).
- The audit table records updates, not inserts or deletes, and bulk writes leave no audit row ([SPEC-001 §3.3](docs/spec/SPEC-001-orm.md#33-behaviors)).

**Tenancy and cache**

- The tenant column is a string named `tenant_id`. Read models and direct connection calls add no tenant condition of their own; bulk writes refuse tenant-scoped and versioned entities ([Request boundaries](docs/ORM-REVIEW.md#request-boundaries)).
- In Swoole or RoadRunner, `TenantContext` must be fiber-scoped by the application ([ADR-007](docs/adr/ADR-007-strategy-based-tenancy.md)).
- `ReadModelQuery::withCache()` keeps rows by the SQL and its bindings: a query whose rows depend on the tenant or the user names them in its conditions. Inside a transaction, where row-level security applies the tenant, nothing is cached ([SPEC-001 §11.2](docs/spec/SPEC-001-orm.md#112-query-cache)).
- The in-process entity cache of one worker does not see the writes of another: a row can be stale until its TTL ends. A tenant-scoped entity cannot be cached ([SPEC-001 §11.1](docs/spec/SPEC-001-orm.md#111-entity-cache)).

**Migrations**

- MySQL and MariaDB commit DDL as it runs, so a migration that fails halfway there leaves what it had already created ([Schema and telemetry](docs/ORM-REVIEW.md#schema-and-telemetry)).
- `migrate:rollback` knows the last migration by the clock of the database server. After that was set back, it can take an older one ([ADR-023](docs/adr/ADR-023-migration-commands-and-recipe.md)).

## Architecture

[SPEC-001](docs/spec/SPEC-001-orm.md#2-architecture) has the layer diagram, from the repositories down to the connection, and the 27 decision records are indexed in [`docs/`](docs/README.md).

## Ecosystem

The ORM writes domain events in the flush transaction. The optional [relay](docs/ORM-REVIEW.md#outbox-rollout) polls one event under a row lock. Applications provide the publisher, shared cache and telemetry exporter. The integration ports include `QueryLogger`, `EntityCache` and `QueryCache`.

## Errors

Every exception implements `KaririCode\ORM\Exception\OrmException` and carries a
code of the range 5200–5399, a case of `OrmCode`. Each code has its own final class, and the
classes of a block share an interface, so one `catch` serves the block
([ADR-022](docs/adr/ADR-022-specification-4-8-1-one-class-per-failure.md)).

| Catch | Codes | When |
|---|---|---|
| `MappingException` | 5201–5210, 5341–5355 | the attributes describe something the ORM cannot use, or a generated entity was not written |
| `HydrationException` | 5211–5215 | a stored value does not fit the property |
| `QueryException` | 5221 | a statement failed in the database |
| `QueryDefinitionException` | 5222–5229, 5331–5333 | a query or bulk write was refused before it ran |
| `InvalidCursorException` | 5230 | a client sent a malformed cursor; a value that does not fit the type of its column fails in PostgreSQL, as 5221 |
| `TransactionException` | 5231–5234, 5236–5239 | a transaction or a lock could not be opened, kept or ended |
| `OptimisticLockException` | 5235 | another transaction changed the row |
| `OutboxEventConflictException` | 5240 | an event id is already stored with other content |
| `EntityNotFoundException` | 5241–5242 | `get()` or a lazy reference found no row |
| `SoftDeleteException` | 5251–5253 | the entity cannot be soft-deleted or restored |
| `ReadOnlyException` | 5261 | a write to a read-only entity |
| `TenancyException` | 5271–5273 | no tenant is active, or the call would cross tenants |
| `ConnectionException`, `ConnectionQuarantinedException` | 5281, 5282 | the database is away, or a lost connection left a result unknown |
| `MigrationException` | 5291–5299 | a migration could not be locked, applied, reverted or written |
| `SpecificationException` | 5301–5302 | a specification on a field or value the entity does not support |
| `RepositoryException` | 5311–5312 | no usable repository for the class |
| `FlushListenerException` | 5321 | a listener failed after the commit; the data is stored |
| `BatchInsertMismatchException` | 5322 | a grouped INSERT stored fewer rows than it carried |
| `ServiceBindingException` | 5361 | the container holds a service of the wrong type |

[SPEC-001 §13](docs/spec/SPEC-001-orm.md#13-error-code-map) describes the codes one by one.

## Conformance

This revision declares KaririCode Specification 4.11.0, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.11.0 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 (component scope) |
| Error codes | 5200–5399 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 231 public types tagged `@api` are covered: within 8.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.11.0 §32.3); [ADR-022](docs/adr/ADR-022-specification-4-8-1-one-class-per-failure.md) lists what 7.0.0 renamed. The 15 types tagged `@internal` are implementation: other packages do not use them, and they may change in any release. Message texts, performance and cache or serialized formats are not part of the promise.

Two releases made exceptions, to correct defects. 8.3.0 refuses, for security, cursors that 8.2.1 accepted although they were malformed or empty, or held a list, a map or a null id ([ADR-008](docs/adr/ADR-008-cursor-pagination.md)). 8.4.0 changes what these calls do; the [changelog](CHANGELOG.md) says how to upgrade:

- For security, each condition of a read model has its own parentheses, so an `OR` inside one no longer leaves the others.
- `or()` with a specification without a condition selects every row, and only the rows of the other side before.
- `count()` of a grouped or DISTINCT read model is the number of its rows, and that of its first group before.
- `persist()` or `save()` after an unflushed `remove()` keeps the entity.
- A `belongs_to` set to null clears its foreign key, and changed nothing before.
- A flushed removal lasts: a relation that still holds the entity does not insert it again. The cascade of a removal leaves a child that went to another parent.
- A flush refuses more references that give no key: to an entity without a row that nobody persisted, and to one that was not read before `resetForRequest()` or a failed flush. It wrote a wrong key or none.
- `persist()` of a soft-deleted entity writes to its own row, and inserted a second one before.
- `restore()` of an entity whose row a flush deleted is refused, and so is `persist()` of one whose `readonly` id the database has generated.
- A cursor of a read model is refused when its `ORDER BY` has an expression before a column, and so are two values for one placeholder of a query or of composed specifications. The pages and the rows were wrong.
- `migrate:rollback` reverts the migration applied last, and the one with the highest version before. Two migrations with the same version are refused.

## Development

The tools come from
[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`), with
the configuration files committed at the root. Install once the release that
[ci.yml](.github/workflows/ci.yml) pins by version and SHA-256, then run the
commands below. The package has no `require-dev`, Docker or Makefile.

```bash
composer install     # the runtime dependencies, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
kcode --no-docker spec:check  # verify the declared specification and root configs
composer check       # style, PHPStan, Psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan, fail-closed tests
composer sbom        # CycloneDX 1.5 to sbom.cdx.json
composer perf-cachegrind  # the instructions of a hydration, where Valgrind is installed (ADR-022)
```

[CONTRIBUTING.md](CONTRIBUTING.md) lists every gate and its threshold.

### Running the tests

```bash
composer test                       # SQLite + unit tests; PostgreSQL/MySQL suites are skipped
ORM_TEST_PGSQL_DSN="pgsql:host=127.0.0.1;dbname=orm_test" \
ORM_TEST_PGSQL_USER=owner ORM_TEST_PGSQL_PASSWORD=… \
ORM_TEST_PGSQL_APP_USER=app ORM_TEST_PGSQL_APP_PASSWORD=… \
ORM_TEST_MYSQL_DSN="mysql:host=127.0.0.1;dbname=orm_test" ORM_TEST_MYSQL_USER=… ORM_TEST_MYSQL_PASSWORD=… \
composer test                       # full matrix
```

The PostgreSQL app role must NOT own the tables: RLS does not apply to owners or superusers. CI does the same with service containers (the `databases` job in `.github/workflows/ci.yml`).

## Documentation

- [SPEC-001: KaririCode\ORM Component Specification](docs/spec/SPEC-001-orm.md)
- [Worker, outbox and upgrade guide](docs/ORM-REVIEW.md)
- [Architecture decision records](docs/adr) (27)
- [Benchmarks against PDO and Doctrine](benchmarks/README.md) and [performance studies](docs/performance-studies/README.md)
- [QD-V4110-COMPLIANCE: kariricode/orm 8.3.0](docs/quality/QD-V4110-COMPLIANCE.md)
- [QD-V480-COMPLIANCE: kariricode/orm](docs/quality/QD-V480-COMPLIANCE.md)
- [QD-V460-COMPLIANCE: kariricode/orm](docs/quality/QD-V460-COMPLIANCE.md)
- [QD-V433 — kariricode/orm compliance record](docs/quality/QD-V433-COMPLIANCE.md)
- [QD-V433: ORM 4.8.0 — gap analysis against Spec V4.3.3](docs/quality/QD-V433-GAP-ANALYSIS.md)
- [QD-V4103: the move to ASVS level 2](docs/quality/QD-V4103-ORM-L2-CANDIDATE.md)
- [KaririCode\ORM — Documentation](docs/README.md)

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/orm/issues); pull requests
must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework

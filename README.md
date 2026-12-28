# KaririCode ORM

[![CI](https://github.com/KaririCode-PHP/orm/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/orm/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/orm)](https://packagist.org/packages/kariricode/orm)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.8.1-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.8.1)

Data Mapper ORM with readonly entities, a Unit of Work with optimistic locking, tenancy and a transactional outbox.

**PHP 8.4 Data Mapper: readonly entities, Unit of Work with optimistic locking, multi-tenancy (PostgreSQL RLS / bound tenant predicates), cursor pagination, CQRS read models and a transactional outbox.**

## Contents

- [Overview](#overview)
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
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

- Runtime dependencies are interfaces and exception bases only: `kariricode/contract`, `kariricode/exception`, and the PSR-3, PSR-16 and PSR-20 interfaces; PostgreSQL, MySQL and SQLite through one `Dialect` abstraction, schema tooling and migrations included.
- Plugs into the ecosystem through PSR: a PSR-20 clock, a PSR-3 logger, a PSR-16 cache shared between processes, a PSR-14 dispatcher for domain events, and `OrmServiceProvider` for any kariricode/contract container.
- Entities are plain PHP objects with `readonly` properties — no base class, no generated proxy classes: lazy relations are PHP 8.4 lazy ghosts of the entity's own class.
- The mapping is applied, not just read: eager and lazy relations, cascade persist and remove, polymorphic relations, Single Table Inheritance, sequence ids with an allocation size, `#[PostLoad]`, indexes and a second-level cache of rows (ADR-018).
- Tenant isolation, soft-delete and global scopes are applied by the repository, not remembered by callers.
- Every SQL value is bound; client cursors can never choose columns.

## Requirements

- PHP ^8.4
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.11
- [kariricode/exception](https://github.com/KaririCode-PHP/exception) ^2.0.3
- [psr/clock](https://packagist.org/packages/psr/clock) ^1.0
- [psr/log](https://packagist.org/packages/psr/log) ^3.0
- [psr/simple-cache](https://packagist.org/packages/psr/simple-cache) ^3.0

## Installation

```bash
composer require kariricode/orm
```

## Usage

```php
// illustrative — $em is an EntityManager connected to your database
use KaririCode\ORM\Attribute as ORM;          // avoids the Entity attribute/contract name clash
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'articles')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class Article implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;                   // assigned by the database after INSERT

    #[ORM\Version]
    public int $version = 0;                   // mutable: incremented on every UPDATE

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(#[ORM\Column] public string $title) {}
}

$em->persist($article = new Article('Hello'));
$em->flush();                                  // $article->id is now set

$article->title = 'Hello, world';
$em->flush();                                  // still managed: minimal UPDATE ... WHERE version = :v
```

Column types are inferred from PHP types when `type:` is omitted (`DateTimeImmutable` → `datetime_immutable`, `array` → `json`, enums → their class).

## Single table inheritance

```php
// illustrative — $em is an EntityManager connected to your database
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

$em->getRepository(Payment::class)->findAll();      // CardPayment and PixPayment instances
$em->getRepository(PixPayment::class)->findAll();   // WHERE kind IN ('pix')
```

Subclasses take the root's table, soft delete and cache region; a row has one instance whichever class finds it (SPEC-001 §3.4).

## Repositories & specifications

```php
// illustrative — $em, the specifications and $request are your application's
$repo  = $em->getRepository(Article::class);
$items = $repo->findAll((new Published())->or(new Featured()));   // soft-delete and tenant filters still apply
$page  = $repo->paginate(null, limit: 20, cursor: $request->cursor);
```

## Unit of Work semantics

Entities stay managed after `flush()`; only entities with real changes are updated and stamped by behaviors. After a failed flush, the UoW and the identity map are cleared — reload before retrying (ADR-014).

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

Run these commands from the application root with KaririCode CLI 5.2.0 or\nnewer and KaririCode ORM 8.1.1 or newer.

```bash
kcli make:migration "Create the users table"
# Edit the generated file in database/migrations/ before applying it.
kcli migrate:status
kcli migrate --dry-run
kcli migrate
```

`migrate:status` lists pending migrations. `migrate --dry-run` previews
pending versions without applying them or creating the migration history
table. `migrate` applies them in version order. To undo the last applied
migration, review its `down()` operation before running:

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

- Mapping is by attributes only: entities carry the ORM's attributes, with no XML or YAML mapping ([ADR-001](docs/adr/ADR-001-attribute-only-mapping.md)).
- Pagination is by cursor: there is no jump to an arbitrary page N ([ADR-008](docs/adr/ADR-008-cursor-pagination.md)).
- Cascading soft delete touches only relations already loaded ([ADR-010](docs/adr/ADR-010-soft-delete-semantics.md)).
- Optimistic locking does not retry: callers catch `OptimisticLockException` and retry with a fresh entity ([ADR-011](docs/adr/ADR-011-optimistic-locking.md)). It is a `Conflict` of kariricode/contract, so an edge answers 409 or ABORTED and a queue retries the job with backoff ([ADR-021](docs/adr/ADR-021-optimistic-lock-is-a-conflict.md)).
- In Swoole or RoadRunner, `TenantContext` must be fiber-scoped by the application ([ADR-007](docs/adr/ADR-007-strategy-based-tenancy.md)).

## Architecture

27 ADRs and SPEC-001 live in [`docs/`](docs/README.md); the quality record is [QD-V480](docs/quality/QD-V480-COMPLIANCE.md). The error-code range is 5200–5399: each code has its own final class, and the classes of a block implement its interface (`MappingException`, `QueryDefinitionException`, …), one `catch` for the block ([SPEC-001 §13](docs/spec/SPEC-001-orm.md#13-error-code-map), [ADR-022](docs/adr/ADR-022-specification-4-8-1-one-class-per-failure.md)).

## Ecosystem

The ORM writes domain events in the flush transaction. The optional [relay](docs/ORM-REVIEW.md#outbox-rollout) polls one event under a row lock. Applications provide the publisher, shared cache and telemetry exporter. The integration ports include `QueryLogger`, `EntityCache` and `QueryCache`.

## Conformance

This candidate retains the historical KaririCode Specification 4.8.1 declaration and ARFA 1.3 level 1, with component-scoped ASVS 5.0 level 2 controls (§22) mapped to tests in [SECURITY.md](SECURITY.md). The previous release record is [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md); it is not an admission record for this candidate. The [local L2 migration record](docs/quality/QD-V4103-ORM-L2-CANDIDATE.md) documents the measured checks. Final G6 evidence and production admission must be established independently for the exact candidate.

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.8.1 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 (component scope) |
| Error codes | 5200–5399 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 226 public types tagged `@api` are covered: within 8.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.8.1 §32.3); [ADR-022](docs/adr/ADR-022-specification-4-8-1-one-class-per-failure.md) lists what 7.0.0 renamed. The 11 types tagged `@internal` are implementation: other packages do not use them, and they may change in any release. Message texts, performance and cache or serialized formats are not part of the promise.

## Development

The gates use the signed, admitted [KaririCode DevKit 1.14.0](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.14.0)
with the root configuration files and its bundled Specification 4.10.1.
The first-party cognitive rule uses the E-099 numerical reference without
changing the configured ceilings. The [CI workflow](.github/workflows/ci.yml)
pins the PHAR version and SHA-256. The package has no `require-dev`, Docker or Makefile.
The prior specification and ARFA declarations are retained; the ASVS level reflects the scoped controls documented and tested in SECURITY.md.

```bash
composer install     # the runtime dependencies, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
kcode --no-docker spec:check  # verify the declared specification and root configs
composer check       # style, PHPStan, Psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan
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
- [Architecture decision records](docs/adr) (22)
- [QD-V480-COMPLIANCE: kariricode/orm](docs/quality/QD-V480-COMPLIANCE.md)
- [QD-V460-COMPLIANCE: kariricode/orm](docs/quality/QD-V460-COMPLIANCE.md)
- [QD-V433 — kariricode/orm compliance record](docs/quality/QD-V433-COMPLIANCE.md)
- [QD-V433: ORM 4.8.0 — gap analysis against Spec V4.3.3](docs/quality/QD-V433-GAP-ANALYSIS.md)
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

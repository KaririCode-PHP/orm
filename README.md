# KaririCode\ORM

**PHP 8.4 Data Mapper: readonly entities, Unit of Work with optimistic locking, multi-tenancy (PostgreSQL RLS / MySQL WHERE), cursor pagination, CQRS read models and a transactional outbox.**

![PHP](https://img.shields.io/badge/PHP-8.4%2B-777BB4) ![License](https://img.shields.io/badge/license-MIT-green) ![ARFA](https://img.shields.io/badge/ARFA-1.3-blue) ![Tests](https://img.shields.io/badge/tests-508%20passing-brightgreen)

Part of the KaririCode Framework — ARFA 1.3 · Specification V4.3.3 · `kariricode/contract` 2.11.

## Why KaririCode\ORM

- Runtime dependencies are interfaces and exception bases only: `kariricode/contract`, `kariricode/exception`, and the PSR-3, PSR-16 and PSR-20 interfaces; PostgreSQL, MySQL and SQLite through one `Dialect` abstraction, schema tooling and migrations included.
- Plugs into the ecosystem through PSR: a PSR-20 clock, a PSR-3 logger, a PSR-16 cache shared between processes, a PSR-14 dispatcher for domain events, and `OrmServiceProvider` for any kariricode/contract container.
- Entities are plain PHP objects with `readonly` properties — no base class, no generated proxy classes: lazy relations are PHP 8.4 lazy ghosts of the entity's own class.
- The mapping is applied, not just read: eager and lazy relations, cascade persist and remove, polymorphic relations, Single Table Inheritance, sequence ids with an allocation size, `#[PostLoad]`, indexes and a second-level cache of rows (ADR-018).
- Tenant isolation, soft-delete and global scopes are applied by the repository, not remembered by callers.
- Every SQL value is bound; client cursors can never choose columns.

## Installation

```bash
composer require kariricode/orm
```

`kariricode/contract` 2.11.0 is not tagged on Packagist yet. Until it is, point Composer at a local copy:

```bash
composer config repositories.kariricode-contract '{"type":"path","url":"../kariricode-contract","options":{"symlink":false}}'
```

## Quick Start

```php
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

## Single Table Inheritance

```php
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

## Repositories & Specifications

```php
$repo  = $em->getRepository(Article::class);
$items = $repo->findAll((new Published())->or(new Featured()));   // soft-delete and tenant filters still apply
$page  = $repo->paginate(null, limit: 20, cursor: $request->cursor);
```

## Unit of Work Semantics

Entities stay managed after `flush()`; only entities with real changes are updated and stamped by behaviors. After a failed flush, the UoW and the identity map are cleared — reload before retrying (ADR-014).

## Multi-Tenancy

| Database   | Isolation                        | Advisory locks                         |
|------------|----------------------------------|----------------------------------------|
| PostgreSQL | RLS via `set_config`             | `pg_advisory_xact_lock` (transaction)  |
| MySQL      | bound `tenant_id = :__tenant_id` on every read of a tenant-scoped entity | `GET_LOCK`, released at transaction end |
| SQLite     | none (single tenant)             | no-op                                   |

The strategy is chosen from the PDO driver unless one is injected. `#[Entity(rlsEnabled: true)]` marks an entity as tenant-scoped on every database: RLS on PostgreSQL, the WHERE predicate on MySQL, `find()` included. Raw SQL (`AbstractRepository::query()`, read models) adds its own.

## Ecosystem Position

Standalone. The ORM writes the outbox and offers ports for a query logger (`QueryLogger`), an entity cache (`EntityCache`) and a read-model cache (`QueryCache`); the outbox relay, a shared cache backend and log shipping belong to the application, where `kariricode/event-dispatcher`, `kariricode/cache` and `kariricode/logging` can provide them.

## Architecture

20 ADRs and SPEC-001 live in [`docs/`](docs/README.md); the quality record is [QD-V433](docs/quality/QD-V433-COMPLIANCE.md). The error-code range is 5200–5399.

## Metrics

| Metric | Value |
|---|---|
| Source | 151 files |
| Tests | 508 tests, 3554 assertions on SQLite (30 of them conformance checks); CI also runs the integration suite on PostgreSQL 16 and MariaDB 10.11, where 50 more cases need a real server |
| Static analysis | PHPStan level max (strict and PHPUnit rules) and Psalm error level 1: 0 errors |
| Mutation testing | MSI 90.2% on the code the suites run, 3070 mutants (Spec V4.3.3 asks for 80%; QD-V433) |

## Running the Tests

```bash
composer test                       # SQLite + unit tests; PostgreSQL/MySQL suites are skipped
ORM_TEST_PGSQL_DSN="pgsql:host=127.0.0.1;dbname=orm_test" \
ORM_TEST_PGSQL_USER=owner ORM_TEST_PGSQL_PASSWORD=… \
ORM_TEST_PGSQL_APP_USER=app ORM_TEST_PGSQL_APP_PASSWORD=… \
ORM_TEST_MYSQL_DSN="mysql:host=127.0.0.1;dbname=orm_test" ORM_TEST_MYSQL_USER=… ORM_TEST_MYSQL_PASSWORD=… \
composer test                       # full matrix
```

The PostgreSQL app role must NOT own the tables: RLS does not apply to owners or superusers. CI does the same with service containers (the `databases` job in `.github/workflows/ci.yml`).

## Development

The gates run through KaririCode Devkit (`kcode` 1.3.1), with the configs
committed at the root; the package has no `require-dev`, Docker or
Makefile.

```bash
composer install     # the runtime dependencies, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
composer check       # style, PHPStan, Psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan
composer sbom        # CycloneDX 1.5 to sbom.cdx.json
```

[CONTRIBUTING.md](CONTRIBUTING.md) lists every gate and its threshold.

## License

MIT © Walmir Silva — KaririCode Framework

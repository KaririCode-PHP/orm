# KaririCode\ORM

**PHP 8.4 Data Mapper: readonly entities, Unit of Work with optimistic locking, multi-tenancy (PostgreSQL RLS / MySQL WHERE), cursor pagination, CQRS read models and a transactional outbox.**

![PHP](https://img.shields.io/badge/PHP-8.4%2B-777BB4) ![License](https://img.shields.io/badge/license-MIT-green) ![ARFA](https://img.shields.io/badge/ARFA-1.3-blue) ![Tests](https://img.shields.io/badge/tests-178%20passing-brightgreen)

Part of the KaririCode Framework — ARFA 1.3 · Specification V4.3.3 · `kariricode/contract` 2.11.

## Why KaririCode\ORM

- Zero runtime dependencies; PostgreSQL, MySQL and SQLite through one `Dialect` abstraction.
- Entities are plain PHP objects with `readonly` properties — no proxies, no base class.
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
| MySQL      | bound `tenant_id = :__tenant_id` | `GET_LOCK`, released at transaction end |
| SQLite     | none (single tenant)             | no-op                                   |

The strategy is chosen from the PDO driver unless one is injected.

## Ecosystem Position

Standalone. Optional integrations: `kariricode/event-dispatcher` (outbox relay), `kariricode/cache` (second-level cache), `kariricode/logging` (query logger).

## Architecture

17 ADRs and SPEC-001 live in [`docs/`](docs/README.md); the quality record is [QD-V433](docs/quality/QD-V433-COMPLIANCE.md). The error-code range is 5200–5399.

## Metrics

| Metric | Value |
|---|---|
| Source | 138 files |
| Tests | 325 tests, 932 assertions on SQLite; CI also runs the integration suite on PostgreSQL 16 and MariaDB 10.11, where 30 more cases need a real server |
| Static analysis | PHPStan level max (strict and PHPUnit rules) and Psalm error level 1: 0 errors |
| Mutation testing | MSI 88.8% on the code the suites run (Spec V4.3.3 asks for 80%; QD-V433) |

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

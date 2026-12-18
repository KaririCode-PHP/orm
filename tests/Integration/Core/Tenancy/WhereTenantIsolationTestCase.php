<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\TenancyException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── WhereTenantIsolationTestCase ─────────────────────────────────────

/**
 * WHERE-based isolation (MySqlTenantStrategy): every read of a tenant-scoped
 * entity carries the tenant predicate, find() by id included, and a global
 * entity stays readable while a tenant is active (ADR-007).
 */
abstract class WhereTenantIsolationTestCase extends TestCase
{
    private const array SCHEMA = [
        'DROP TABLE IF EXISTS wt_notes',
        'DROP TABLE IF EXISTS wt_countries',
        'CREATE TABLE wt_notes (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(36) NOT NULL, body VARCHAR(100) NOT NULL)',
        'CREATE TABLE wt_countries (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL)',
        "INSERT INTO wt_notes (id, tenant_id, body) VALUES ('n1', 'acme', 'acme note'), ('n2', 'globex', 'globex note')",
        "INSERT INTO wt_countries (id, name) VALUES (1, 'Brazil')",
    ];

    private Session $session;

    abstract protected function connection(): Connection;

    protected function setUp(): void
    {
        $connection = $this->connection();
        foreach (self::SCHEMA as $sql) {
            $connection->execute($sql);
        }
        $this->session = SessionFactory::create($connection);
    }

    #[Test]
    public function anotherTenantsRowIsNotFoundByItsId(): void
    {
        $this->session->setTenant('acme');
        $notes = $this->session->getRepository(ScopedNoteFixture::class);

        self::assertNull($notes->find('n2'));
        self::assertSame('acme note', $notes->find('n1')?->body);
    }

    #[Test]
    public function queriesReturnOnlyTheActiveTenantsRows(): void
    {
        $this->session->setTenant('globex');
        $notes = $this->session->getRepository(ScopedNoteFixture::class);

        self::assertSame(['n2'], array_map(static fn(ScopedNoteFixture $note): string => $note->id, $notes->findAll()));
        self::assertSame(1, $notes->count());
    }

    #[Test]
    public function aGlobalEntityStaysReadableWhileATenantIsActive(): void
    {
        $this->session->setTenant('acme');
        $countries = $this->session->getRepository(CountryFixture::class);

        self::assertCount(1, $countries->findAll());
        self::assertSame('Brazil', $countries->find(1)?->name);
    }

    #[Test]
    public function aTenantScopedReadWithoutATenantFailsClosed(): void
    {
        $this->expectException(TenancyException::class);

        $this->session->getRepository(ScopedNoteFixture::class)->findAll();
    }
}

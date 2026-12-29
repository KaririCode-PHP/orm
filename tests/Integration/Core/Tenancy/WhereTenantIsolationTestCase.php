<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\TenancyException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedLinkFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\LabelFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedPostFixture;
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
    private Connection $db;

    abstract protected function connection(): Connection;

    protected function setUp(): void
    {
        $connection = $this->db = $this->connection();
        foreach (self::SCHEMA as $sql) {
            $connection->execute($sql);
        }
        $this->session = SessionFactory::create($connection);
    }

    private function links(): void
    {
        $this->db->execute('DROP TABLE IF EXISTS wt_links');
        $this->db->execute('CREATE TABLE wt_links (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(36) NOT NULL, parent_id VARCHAR(36) NULL, FOREIGN KEY (parent_id) REFERENCES wt_links(id))');
        $this->session->setTenant('acme');
    }

    #[Test]
    public function aLazyReferenceCannotCrossATenantBoundary(): void
    {
        $this->links();
        $this->db->execute("INSERT INTO wt_links VALUES ('p','globex',NULL), ('c','acme','p')");
        $child = $this->session->getRepository(ScopedLinkFixture::class)->get('c');
        self::assertNotNull($child->parent);
        $this->expectException(\KaririCode\ORM\Exception\EntityNotFoundByIdException::class);
        self::assertSame('acme', $child->parent->tenantId);
    }

    #[Test]
    public function oldGhostCannotReadInANewRequest(): void
    {
        $this->links();
        $this->db->execute("INSERT INTO wt_links VALUES ('p','globex',NULL), ('c','acme','p')");
        $child = $this->session->getRepository(ScopedLinkFixture::class)->get('c');
        self::assertNotNull($child->parent);
        $this->session->resetForRequest();
        $this->session->setTenant('globex');
        $this->expectException(TenancyException::class);
        self::assertSame('acme', $child->parent->tenantId);
    }

    #[Test]
    public function mixedRemovalsRespectForeignKeysRegardlessOfSchedulingOrder(): void
    {
        $this->links();
        $parent = new ScopedLinkFixture('p', 'acme');
        $child = new ScopedLinkFixture('c', 'acme');
        $child->parent = $parent;
        $this->session->persist($child);
        $this->session->persist($parent);
        $this->session->flush();
        $this->session->remove($parent);
        $this->session->forceDelete($child);
        $this->session->flush();
        self::assertSame([], $this->db->fetchAll('SELECT id FROM wt_links'));
    }

    #[Test]
    public function cyclicReferencesAbortBeforeAnyInsert(): void
    {
        $this->links();
        $a = new ScopedLinkFixture('a', 'acme');
        $b = new ScopedLinkFixture('b', 'acme');
        $a->parent = $b;
        $b->parent = $a;
        $this->session->persist($a);
        $this->session->persist($b);
        try {
            $this->session->flush();
            self::fail('Expected cycle rejection');
        } catch (\KaririCode\ORM\Exception\CyclicDependencyException) {
            self::assertFalse($this->db->inTransaction());
            self::assertSame([], $this->db->fetchAll('SELECT id FROM wt_links'));
        }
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

    #[Test]
    public function aWarmIdentityMapStillRequiresAnActiveTenant(): void
    {
        $this->session->setTenant('acme');
        $notes = $this->session->getRepository(ScopedNoteFixture::class);
        self::assertNotNull($notes->find('n1'));
        $this->session->tenantContext->clear();
        $this->expectException(TenancyException::class);
        $notes->find('n1');
    }

    #[Test]
    public function switchingTenantRequiresAnExplicitReset(): void
    {
        $this->session->setTenant('acme');
        $this->session->getRepository(ScopedNoteFixture::class)->find('n1');
        $this->expectException(TenancyException::class);
        $this->session->setTenant('globex');
    }

    #[Test]
    public function forgedOwnerCannotDeleteAnotherTenantsRow(): void
    {
        $this->session->setTenant('acme');
        $this->session->forceDelete(new ScopedNoteFixture('n2', 'acme', 'fake'));
        try {
            $this->session->flush();
            self::fail('Expected a rejected write');
        } catch (TenancyException) {
            self::assertNotNull($this->db->fetchOne("SELECT id FROM wt_notes WHERE id = 'n2'"));
            self::assertFalse($this->db->inTransaction());
        }
    }

    #[Test]
    public function anInsertCannotChooseItsTenant(): void
    {
        $this->session->setTenant('acme');
        $this->expectException(TenancyException::class);
        $this->session->persist(new ScopedNoteFixture('n3', 'globex', 'fake'));
        $this->session->flush();
    }

    #[Test]
    public function aScopedInsertRequiresATenant(): void
    {
        $this->expectException(TenancyException::class);
        $this->session->persist(new ScopedNoteFixture('n3', 'globex', 'fake'));
        $this->session->flush();
    }

    #[Test]
    public function aGlobalStreamLeavesTheOuterTransactionOpen(): void
    {
        $this->db->beginTransaction();
        try {
            $repo = $this->session->getRepository(CountryFixture::class);
            self::assertInstanceOf(\KaririCode\ORM\Core\Repository\AbstractRepository::class, $repo);
            self::assertCount(1, iterator_to_array($repo->stream()));
            self::assertTrue($this->db->inTransaction());
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    #[Test]
    public function aGlobalEntityLeadsThroughAPivotOnlyToRowsOfTheTenant(): void
    {
        foreach ([
            'DROP TABLE IF EXISTS wt_posts',
            'DROP TABLE IF EXISTS wt_labels',
            'DROP TABLE IF EXISTS wt_post_labels',
            'CREATE TABLE wt_posts (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(36) NOT NULL, title VARCHAR(100) NOT NULL)',
            'CREATE TABLE wt_labels (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL)',
            'CREATE TABLE wt_post_labels (post_id VARCHAR(36) NOT NULL, label_id INTEGER NOT NULL, tenant_id VARCHAR(36) NOT NULL)',
            "INSERT INTO wt_posts VALUES ('p1', 'acme', 'linked'), ('p2', 'globex', 'of another'), ('p3', 'acme', 'linked by another')",
            "INSERT INTO wt_labels VALUES (1, 'news')",
            "INSERT INTO wt_post_labels VALUES ('p1', 1, 'acme'), ('p2', 1, 'acme'), ('p3', 1, 'globex')",
        ] as $sql) {
            $this->db->execute($sql);
        }
        $this->session->setTenant('acme');
        $label = $this->session->getRepository(LabelFixture::class)->get(1);
        $this->session->loadRelations([$label], ['posts']);

        self::assertSame(['p1'], array_map(static fn(ScopedPostFixture $post): string => $post->id, $label->posts));
    }

    #[Test]
    public function oneWorkerAlternatesTenantsAndResetsItsState(): void
    {
        $notes = $this->session->getRepository(ScopedNoteFixture::class);
        for ($i = 0; $i < 500; ++$i) {
            $even = $i % 2 === 0;
            $this->session->setTenant($even ? 'acme' : 'globex');
            try {
                self::assertNull($notes->find($even ? 'n2' : 'n1'));
                self::assertNotNull($notes->find($even ? 'n1' : 'n2'));
            } finally {
                $this->session->resetForRequest();
            }
            self::assertNull($this->session->tenantContext->current());
            self::assertFalse($this->db->inTransaction());
        }
    }
}

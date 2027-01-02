<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Core\Bulk\BulkOperator;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Query\UnsafeQueryRule;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Exception\InvalidIdentifierException;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Core\Tenancy\TenantBreach;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\LabelFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedDraftFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedNoteFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedBranchFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\ScopedPostFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\SwitchableTenantStrategy;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\UnmappedTenantFixture;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\WideningSpecification;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── TenantBoundaryTest ───────────────────────────────────────────────

/** The writes and loads that would cross from one tenant into another (ADR-007, ADR-024). */
final class TenantBoundaryTest extends TestCase
{
    private SwitchableTenantStrategy $strategy;
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), tenantStrategy: $this->strategy = new SwitchableTenantStrategy(isPerTransaction: true));
        foreach ([
            'CREATE TABLE wt_notes (id TEXT PRIMARY KEY, tenant_id TEXT NULL, body TEXT NOT NULL)',
            'CREATE TABLE wt_posts (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, title TEXT NOT NULL)',
            'CREATE TABLE wt_labels (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE wt_post_labels (post_id TEXT NOT NULL, label_id INTEGER NOT NULL, tenant_id TEXT NOT NULL)',
            'CREATE TABLE orm_outbox (event_id TEXT NOT NULL UNIQUE, event_type TEXT NOT NULL, payload TEXT NOT NULL, occurred_at TEXT NOT NULL)',
            "INSERT INTO wt_posts VALUES ('p1', 'acme', 'first')",
            "INSERT INTO wt_labels VALUES (1, 'news'), (2, 'sport')",
            "INSERT INTO wt_post_labels VALUES ('p1', 1, 'acme'), ('p1', 2, 'globex')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection);
        $this->session->setTenant('acme');
    }

    #[Test]
    #[Group('fail-closed')]
    public function anEntityThatDoesNotMapItsTenantIsNotInserted(): void
    {
        $this->session->persist(new UnmappedTenantFixture('n1', 'whose?'));

        $this->assertRefused(TenantBreach::TenantColumnUnmapped, $this->session->flush(...));
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM wt_notes'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anEntityMovedToAnotherTenantIsNotUpdated(): void
    {
        $post           = $this->session->getRepository(ScopedPostFixture::class)->get('p1');
        $post->tenantId = 'globex';

        $this->assertRefused(TenantBreach::EntityOfAnotherTenant, $this->session->flush(...));
        self::assertSame(['tenant_id' => 'acme'], $this->connection->fetchOne("SELECT tenant_id FROM wt_posts WHERE id = 'p1'"));
    }

    /** It has a row, so no relation inserts it; its id is not given to a row of this tenant either. */
    #[Test]
    #[Group('fail-closed')]
    public function anEntityThatAnotherTenantReadIsNoReference(): void
    {
        $this->connection->execute('CREATE TABLE wt_branches (id INTEGER PRIMARY KEY, tenant_id TEXT NOT NULL, parent_id INTEGER NULL)');
        $this->connection->execute("INSERT INTO wt_branches VALUES (1, 'globex', NULL)");
        $foreign        = new ScopedBranchFixture('globex');
        $foreign->id    = 1;
        $branch         = new ScopedBranchFixture('acme');
        $branch->parent = $foreign;

        $this->assertRefused(TenantBreach::EntityOfAnotherTenant, fn() => $this->session->persist($branch));
        self::assertSame([['id' => 1]], $this->connection->fetchAll('SELECT id FROM wt_branches'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anUpdateThatFindsNoRowOfTheTenantIsRefused(): void
    {
        $post = $this->session->getRepository(ScopedPostFixture::class)->get('p1');
        $this->connection->execute("UPDATE wt_posts SET tenant_id = 'globex'");
        $post->title = 'changed';

        $this->assertRefused(TenantBreach::ScopedWriteMissed, $this->session->flush(...));
        self::assertSame(['title' => 'first'], $this->connection->fetchOne("SELECT title FROM wt_posts WHERE id = 'p1'"));
    }

    #[Test]
    public function anEventOfATenantsEntityIsWrittenWithoutAChangeOfItsRow(): void
    {
        $post = $this->session->getRepository(ScopedPostFixture::class)->get('p1');
        $post->record('post.read');
        $this->session->flush();

        self::assertSame([['event_type' => 'post.read']], $this->connection->fetchAll('SELECT event_type FROM orm_outbox'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aBulkWriteDoesNotReachATableOfTenants(): void
    {
        $bulk = new BulkOperator($this->connection, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()));

        $this->assertRefused(TenantBreach::BulkOnScopedTable, static fn(): int => $bulk->insert([new ScopedNoteFixture('n1', 'globex', 'planted')]));
        self::assertSame([], $this->connection->fetchAll('SELECT id FROM wt_notes'));
    }

    #[Test]
    public function aGlobalRelationIsReadThroughThePivotRowsOfTheTenant(): void
    {
        $post = $this->session->getRepository(ScopedPostFixture::class)->get('p1');
        $this->strategy->activated = [];
        $this->session->loadRelations([$post], ['labels']);

        // The pivot can be under row-level security too, which needs the tenant in its transaction
        self::assertSame(['acme'], $this->strategy->activated);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(['news'], array_map(static fn(LabelFixture $label): string => $label->name, $post->labels));
    }

    #[Test]
    #[Group('fail-closed')]
    public function theTrashOfAnotherTenantIsNotShown(): void
    {
        $this->connection->execute('CREATE TABLE wt_drafts (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, deleted_at TEXT NULL)');
        $this->connection->execute("INSERT INTO wt_drafts VALUES ('d1', 'acme', '2026-01-01 00:00:00'), ('d2', 'globex', '2026-01-01 00:00:00'), ('d3', 'acme', NULL)");
        $drafts = $this->session->getRepository(ScopedDraftFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $drafts);

        self::assertSame(['d1'], array_column($drafts->onlyTrashed(), 'id'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aSpecificationDoesNotWidenTheReadToAnotherTenant(): void
    {
        $posts = $this->session->getRepository(ScopedPostFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $posts);

        $reads = [
            static fn(): array => $posts->findAll(new WideningSpecification()),
            static fn(): int => $posts->count(new WideningSpecification()),
            static fn(): array => $posts->findAllAs(LabelFixture::class, new WideningSpecification()),
        ];
        foreach ($reads as $read) {
            try {
                $read();
                self::fail('The specification reached past the tenant.');
            } catch (UnsafeQueryException $refused) {
                self::assertSame(UnsafeQueryRule::ScopeWideningSpecification, $refused->rule);
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function theObjectsOfOneTenantAreNotServedToAnother(): void
    {
        $context = new TenantContext();
        $map     = new IdentityMap();
        $map->bindContext($context);
        $context->set('acme');
        self::assertSame('acme', $map->requireTenant());

        $context->clear();
        $context->set('globex');
        $this->assertRefused(TenantBreach::MapOfAnotherTenant, $map->requireTenant(...));
        $this->assertRefused(TenantBreach::ContextAlreadyBound, static fn() => $map->bindContext(new TenantContext()));

        $map->reset();
        self::assertSame('globex', $map->requireTenant());
    }

    #[Test]
    #[Group('fail-closed')]
    public function aColumnThatIsNoNameGivesNoPredicate(): void
    {
        $this->expectException(InvalidIdentifierException::class);

        $this->connection->tenantWhereFragment('acme', '1 = 1 OR tenant_id');
    }

    #[Test]
    #[Group('fail-closed')]
    public function anEmptyTenantIsNoTenant(): void
    {
        $context = new TenantContext();

        $this->assertRefused(TenantBreach::EmptyTenant, static fn() => $context->set(''));
        self::assertFalse($context->isActive());
    }

    /** @param \Closure(): mixed $call */
    private function assertRefused(TenantBreach $breach, \Closure $call): void
    {
        try {
            $call();
            self::fail("{$breach->name} was not refused.");
        } catch (TenantBoundaryException $refused) {
            self::assertSame($breach, $refused->breach);
            self::assertFalse($this->connection->inTransaction());
        }
    }
}

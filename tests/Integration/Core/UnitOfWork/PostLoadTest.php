<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork;

use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\TenantConnectionFactory;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Core\Repository\RepositoryFactory;
use KaririCode\ORM\Session;
use KaririCode\ORM\Core\Tenancy\TenantContext;
use KaririCode\ORM\Tests\Integration\EndToEnd\Fixture\ArticleFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\IdentityMapProbe;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\ReceiptFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\TrailBehavior;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Contract\UnitOfWork as UnitOfWorkContract;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── PostLoadTest ─────────────────────────────────────────────────────

/**
 * Every entity loaded from a row gets its postLoad, behaviors first, on
 * every read path (SPEC-001 §3.2); stateOf() follows an entity through the
 * unit of work (SPEC-001 §4).
 */
final class PostLoadTest extends TestCase
{
    private Connection $connection;
    private Session    $session;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        foreach ([
            'CREATE TABLE receipts (id INTEGER PRIMARY KEY, currency TEXT NOT NULL, parent_id INTEGER NULL)',
            "INSERT INTO receipts (id, currency, parent_id) VALUES (1, 'brl', NULL), (2, 'usd', 1), (3, 'eur', 1)",
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection, $this->behaviors());
    }

    #[Test]
    public function lookaheadDoesNotInitializeAGhostUntilItsPage(): void
    {
        $this->connection->execute('UPDATE receipts SET parent_id = 2 WHERE id = 1');
        $repo = $this->session->getRepository(ReceiptFixture::class);
        $page = $repo->paginate(null, 1);
        $ghost = $page->items[0]->parent;
        self::assertInstanceOf(ReceiptFixture::class, $ghost);
        $ref = new \ReflectionClass(ReceiptFixture::class);
        self::assertTrue($ref->isUninitializedLazyObject($ghost));
        $second = $repo->paginate(null, 1, $page->nextCursor);
        self::assertSame($ghost, $second->items[0]);
        self::assertFalse($ref->isUninitializedLazyObject($ghost));
        self::assertSame(['behavior', 'callback'], $ghost->trail);
    }

    #[Test]
    public function findRunsTheBehaviorsThenThePostLoadMethods(): void
    {
        $receipt = $this->session->getRepository(ReceiptFixture::class)->find(1);

        self::assertInstanceOf(ReceiptFixture::class, $receipt);
        self::assertSame(['behavior', 'callback'], $receipt->trail);
    }

    #[Test]
    public function anEntityTheIdentityMapHoldsIsNotLoadedAgain(): void
    {
        $repository = $this->session->getRepository(ReceiptFixture::class);
        $first      = $repository->find(1);

        self::assertSame($first, $repository->find(1));
        self::assertSame($first, $repository->findAll()[0], 'a list returns the instance the IdentityMap holds');
        self::assertSame(['behavior', 'callback'], $first->trail);
    }

    #[Test]
    public function everyEntityOfAListAndOfAStreamIsLoaded(): void
    {
        $repository = $this->session->getRepository(ReceiptFixture::class);

        foreach ($repository->findAll() as $receipt) {
            self::assertSame(['behavior', 'callback'], $receipt->trail, "receipt {$receipt->id}");
        }

        $freshSession = SessionFactory::create($this->connection, $this->behaviors());
        $fresh        = $freshSession->getRepository(ReceiptFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $fresh);
        $streamed = iterator_to_array($fresh->stream(), false);
        self::assertCount(3, $streamed);
        foreach ($streamed as $receipt) {
            self::assertInstanceOf(ReceiptFixture::class, $receipt);
            self::assertSame(['behavior', 'callback'], $receipt->trail, "streamed receipt {$receipt->id}");
            self::assertSame(EntityState::Detached, $freshSession->stateOf($receipt), 'streamed entities are not tracked');
        }
    }

    #[Test]
    public function aMappedPropertyChangedOnLoadIsWrittenByTheNextFlush(): void
    {
        $receipt = $this->session->getRepository(ReceiptFixture::class)->find(1);

        self::assertSame('BRL', $receipt?->currency);
        self::assertTrue($this->session->isDirty($receipt), 'the snapshot holds the row as read');

        $this->session->flush();
        self::assertSame('BRL', $this->connection->fetchOne('SELECT currency FROM receipts WHERE id = 1')['currency'] ?? null);
    }

    #[Test]
    public function eagerlyLoadedRelatedEntitiesAreLoaded(): void
    {
        $child = $this->session->getRepository(ReceiptFixture::class)->find(2);
        self::assertInstanceOf(ReceiptFixture::class, $child);

        $this->session->loadRelations([$child], ['parent']);

        self::assertSame(['behavior', 'callback'], $child->parent?->trail);
    }

    #[Test]
    public function aLazyGhostIsLoadedWhenItInitializes(): void
    {
        $metadata    = new MetadataRegistry(new AttributeReader());
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap();
        $unitOfWork  = new UnitOfWork($this->connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), $this->behaviors());
        $loader      = (new RelationLoader($metadata, $hydrator, $identityMap, $this->connection))->withUnitOfWork($unitOfWork);

        $ghost = $loader->loadLazy(ReceiptFixture::class, 3);

        self::assertInstanceOf(ReceiptFixture::class, $ghost);
        self::assertSame('EUR', $ghost->currency);
        self::assertSame(['behavior', 'callback'], $ghost->trail);
        self::assertSame(EntityState::Managed, $unitOfWork->stateOf($ghost));
    }

    #[Test]
    public function aUnitOfWorkOfTheApplicationNeedsOnlyTheContract(): void
    {
        $metadata   = new MetadataRegistry(new AttributeReader());
        $hydrator   = new ReadonlyHydrator(new TypeRegistry());
        $unitOfWork = $this->createMock(UnitOfWorkContract::class);
        $unitOfWork->expects(self::once())->method('trackManaged');
        $loader     = (new RelationLoader($metadata, $hydrator, new IdentityMap(), $this->connection))->withUnitOfWork($unitOfWork);

        $ghost = $loader->loadLazy(ReceiptFixture::class, 3);

        self::assertInstanceOf(ReceiptFixture::class, $ghost);
        self::assertSame('eur', $ghost->currency, 'read, and the events left to that unit of work');
    }

    #[Test]
    public function stateOfFollowsAnEntityThroughTheUnitOfWork(): void
    {
        $receipt = new ReceiptFixture(10, 'JPY');
        self::assertSame(EntityState::Detached, $this->session->stateOf($receipt), 'never persisted');

        $this->session->persist($receipt);
        self::assertSame(EntityState::New, $this->session->stateOf($receipt));

        $this->session->flush();
        self::assertSame(EntityState::Managed, $this->session->stateOf($receipt));

        $this->session->remove($receipt);
        self::assertSame(EntityState::Removed, $this->session->stateOf($receipt));

        $this->session->flush();
        self::assertSame(EntityState::Detached, $this->session->stateOf($receipt), 'deleted');

        $loaded = $this->session->getRepository(ReceiptFixture::class)->find(2);
        self::assertInstanceOf(ReceiptFixture::class, $loaded);
        self::assertSame(EntityState::Managed, $this->session->stateOf($loaded));

        $this->session->forceDelete($loaded);
        self::assertSame(EntityState::Removed, $this->session->stateOf($loaded));

        $this->session->resetForRequest();
        self::assertSame(EntityState::Detached, $this->session->stateOf($loaded), 'reset');
    }

    #[Test]
    public function postLoadWaitsUntilTheWholeResultIsHydrated(): void
    {
        [$repositories] = $this->probedWiring();

        $receipts = $repositories->for(ReceiptFixture::class)->findAll();

        self::assertCount(3, $receipts);
        self::assertSame(['last row hydrated', 'callback'], $receipts[0]->trail, 'the first receipt waits for the third');
    }

    #[Test]
    public function eagerLoadingWaitsUntilEveryRelatedEntityIsHydrated(): void
    {
        [$repositories, $loader] = $this->probedWiring();
        $parent = $repositories->for(ReceiptFixture::class)->find(1);
        self::assertInstanceOf(ReceiptFixture::class, $parent);

        $loader->loadEager([$parent], 'children');

        self::assertCount(2, $parent->children);
        self::assertSame(['last row hydrated', 'callback'], $parent->children[0]->trail, 'receipt 2 waits for receipt 3');
    }

    #[Test]
    public function aRestorePendingCountsAsManaged(): void
    {
        $this->connection->execute('CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)');
        $this->connection->execute("INSERT INTO articles (title, status) VALUES ('Kept', 'draft')");
        $article = $this->session->getRepository(ArticleFixture::class)->find(1);
        self::assertInstanceOf(ArticleFixture::class, $article);

        $this->session->remove($article);
        $this->session->restore($article);

        self::assertSame(EntityState::Managed, $this->session->stateOf($article));
    }

    /** @return array{RepositoryFactory, RelationLoader} wired with an IdentityMapProbe on the shared IdentityMap */
    private function probedWiring(): array
    {
        $metadata    = new MetadataRegistry(new AttributeReader());
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap();
        $behaviors   = new BehaviorRegistry();
        $behaviors->register(new IdentityMapProbe($identityMap));
        $unitOfWork  = new UnitOfWork($this->connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), $behaviors);
        $loader      = (new RelationLoader($metadata, $hydrator, $identityMap, $this->connection))->withUnitOfWork($unitOfWork);

        return [new RepositoryFactory(new TenantConnectionFactory($this->connection, new TenantContext()), $metadata, $hydrator, $identityMap, $unitOfWork, $loader), $loader];
    }

    private function behaviors(): BehaviorRegistry
    {
        $behaviors = new BehaviorRegistry();
        $behaviors->register(new TrailBehavior());

        return $behaviors;
    }
}

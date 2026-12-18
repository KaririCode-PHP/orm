<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
use KaririCode\ORM\Core\Hydration\TypeRegistry;
use KaririCode\ORM\Core\Identity\IdentityMap;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Mapping\AttributeReader;
use KaririCode\ORM\Core\Mapping\MetadataRegistry;
use KaririCode\ORM\Core\Outbox\OutboxWriter;
use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\AuthorFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\BookFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\ListingFixture;
use KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture\PriceFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use KaririCode\ORM\Core\UnitOfWork\SnapshotComparer;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── RelatedEntityTrackingTest ────────────────────────────────────────

/**
 * Entities RelationLoader hydrates are managed by the unit of work: a change
 * to one is flushed like a change to an entity a repository loaded, whether
 * it was loaded eagerly or through a lazy ghost (SPEC-001 §8).
 */
final class RelatedEntityTrackingTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        foreach ([
            'CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE books (id INTEGER PRIMARY KEY, author_id INTEGER NULL, title TEXT NOT NULL)',
            "INSERT INTO authors (id, name) VALUES (1, 'Ana')",
            "INSERT INTO books (id, author_id, title) VALUES (100, 1, 'A1'), (101, 1, 'A2')",
        ] as $sql) {
            $this->connection->execute($sql);
        }
    }

    #[Test]
    public function aChangeToAnEagerlyLoadedEntityIsFlushed(): void
    {
        $session = SessionFactory::create($this->connection);
        $authors = $session->getRepository(AuthorFixture::class)->findAll();
        $session->loadRelations($authors, ['books']);

        $authors[0]->books[0]->title = 'A1, revised';
        $session->flush();

        self::assertSame('A1, revised', $this->title(100));
        self::assertSame('A2', $this->title(101));
    }

    #[Test]
    public function aLazyGhostLoadsOnFirstAccessAndItsChangesAreFlushed(): void
    {
        $metadata    = new MetadataRegistry(new AttributeReader());
        $hydrator    = new ReadonlyHydrator(new TypeRegistry());
        $identityMap = new IdentityMap();
        $unitOfWork  = new UnitOfWork($this->connection, $metadata, $identityMap, $hydrator, new SnapshotComparer($hydrator), new OutboxWriter(), SessionFactory::timestampable());
        $loader      = (new RelationLoader($metadata, $hydrator, $identityMap, $this->connection))->withUnitOfWork($unitOfWork);
        $this->log->reset();

        $book = $loader->loadLazy(BookFixture::class, 101);
        self::assertInstanceOf(BookFixture::class, $book);
        self::assertSame([], $this->log->all(), 'nothing is read before a property is');

        self::assertSame('A2', $book->title);
        self::assertSame($book, $identityMap->get(BookFixture::class, 101));

        $book->title = 'A2, revised';
        $unitOfWork->flush();

        self::assertSame('A2, revised', $this->title(101));
    }

    #[Test]
    public function aLazyGhostReceivesItsEmbeddedObjectsAndWorksWithoutAUnitOfWork(): void
    {
        $this->connection->execute('CREATE TABLE listings (id INTEGER PRIMARY KEY, title TEXT NOT NULL, price_amount INTEGER NOT NULL, price_currency TEXT NOT NULL, sale_amount INTEGER NULL, sale_currency TEXT NULL)');
        $this->connection->execute("INSERT INTO listings VALUES (1, 'Lamp', 1999, 'BRL', NULL, NULL)");
        $hydrator = new ReadonlyHydrator(new TypeRegistry());
        $loader   = new RelationLoader(new MetadataRegistry(new AttributeReader()), $hydrator, new IdentityMap(), $this->connection);

        $listing = $loader->loadLazy(ListingFixture::class, 1);

        self::assertInstanceOf(ListingFixture::class, $listing);
        self::assertEquals(new PriceFixture(1999, 'BRL'), $listing->price);
        self::assertNull($listing->sale);
    }

    private function title(int $id): mixed
    {
        return $this->connection->fetchOne('SELECT title FROM books WHERE id = :id', ['id' => $id])['title'] ?? null;
    }
}

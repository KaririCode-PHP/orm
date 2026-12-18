<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Exception\EntityNotFoundException;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Core\Relation\LazyCollection;
use KaririCode\ORM\Core\Repository\AbstractRepository;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\IssueFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\MagazineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\PublisherFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── FetchModeTest ────────────────────────────────────────────────────

/**
 * #[Relation(fetch)] on every read: an eager relation loads with its
 * entities in one query, a lazy belongs_to is a ghost read on first access,
 * a lazy to-many a LazyCollection read on first use (SPEC-001 §8).
 */
final class FetchModeTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection          $connection;
    private Session             $session;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        foreach ([
            'CREATE TABLE publishers (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE magazines (id INTEGER PRIMARY KEY, publisher_id INTEGER NULL, title TEXT NOT NULL)',
            'CREATE TABLE issues (id INTEGER PRIMARY KEY, magazine_id INTEGER NOT NULL, number INTEGER NOT NULL)',
            "INSERT INTO publishers (id, name) VALUES (1, 'Abril'), (2, 'Globo')",
            "INSERT INTO magazines (id, publisher_id, title) VALUES (10, 1, 'Veja'), (11, 1, 'Exame'), (12, 2, 'Época'), (13, 999, 'Orphan')",
            'INSERT INTO issues (id, magazine_id, number) VALUES (100, 10, 1), (101, 10, 2), (102, 12, 1)',
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection);
        $this->log->reset();
    }

    #[Test]
    public function aLazyBelongsToIsAGhostReadOnFirstAccess(): void
    {
        $magazines = $this->session->getRepository(MagazineFixture::class);
        $veja      = $magazines->find(10);
        $exame     = $magazines->find(11);
        self::assertInstanceOf(MagazineFixture::class, $veja);
        self::assertInstanceOf(MagazineFixture::class, $exame);
        $publisher = $veja->publisher;
        self::assertInstanceOf(PublisherFixture::class, $publisher);
        self::assertSame($publisher, $exame->publisher, 'one instance per row');
        self::assertTrue((new \ReflectionClass($publisher))->isUninitializedLazyObject($publisher));
        self::assertSame([], $this->queriesOn('publishers'));

        self::assertSame('Abril', $publisher->name);
        self::assertCount(1, $this->queriesOn('publishers'));
        self::assertSame(EntityState::Managed, $this->session->stateOf($publisher));
    }

    #[Test]
    public function aLazyToManyIsALazyCollectionReadOnFirstUse(): void
    {
        $veja = $this->session->getRepository(MagazineFixture::class)->find(10);
        self::assertInstanceOf(MagazineFixture::class, $veja);
        $issues = $veja->issues;
        self::assertInstanceOf(LazyCollection::class, $issues);
        self::assertFalse($issues->isLoaded());
        self::assertSame([], $this->queriesOn('issues'));

        self::assertCount(2, $issues);
        $list = array_values(array_filter($issues->toList(), static fn(object $issue): bool => $issue instanceof IssueFixture));
        self::assertSame([1, 2], array_map(static fn(IssueFixture $issue): int => $issue->number, $list));
        self::assertCount(1, $this->queriesOn('issues'));
        self::assertSame($veja, $list[0]->magazine, "the issues' eager magazine is the instance already loaded");
    }

    #[Test]
    public function streamedEntitiesHaveTheirRelationsWired(): void
    {
        $repository = $this->session->getRepository(MagazineFixture::class);
        self::assertInstanceOf(AbstractRepository::class, $repository);

        foreach ($repository->stream() as $magazine) {
            self::assertInstanceOf(MagazineFixture::class, $magazine);
            self::assertInstanceOf(LazyCollection::class, $magazine->issues, "magazine {$magazine->id}");
        }
    }

    #[Test]
    public function anEagerRelationLoadsWithItsEntitiesInOneQuery(): void
    {
        $publishers = $this->session->getRepository(PublisherFixture::class)->findAll();

        self::assertSame(
            [['Veja', 'Exame'], ['Época']],
            array_map(static fn(PublisherFixture $p): array => array_map(static fn(MagazineFixture $m): string => $m->title, $p->magazines), $publishers),
        );
        self::assertCount(1, $this->queriesOn('magazines'), 'one batch for every publisher');
        self::assertSame($publishers[0], $publishers[0]->magazines[0]->publisher, 'and their lazy publisher is the loaded one');
    }

    #[Test]
    public function aListReadFillsAWaitingGhostWithoutItsOwnQuery(): void
    {
        $veja = $this->session->getRepository(MagazineFixture::class)->find(10);
        self::assertInstanceOf(MagazineFixture::class, $veja);
        $ghost = $veja->publisher;
        self::assertInstanceOf(PublisherFixture::class, $ghost);

        $publishers = $this->session->getRepository(PublisherFixture::class)->findAll();
        $before     = count($this->queriesOn('publishers'));

        self::assertSame($ghost, $publishers[0]);
        self::assertSame('Abril', $ghost->name);
        self::assertCount($before, $this->queriesOn('publishers'), 'the ghost took the list row');
    }

    #[Test]
    public function aGhostOfAMissingRowThrowsOnFirstAccess(): void
    {
        $orphan = $this->session->getRepository(MagazineFixture::class)->find(13);
        self::assertInstanceOf(MagazineFixture::class, $orphan);
        $ghost = $orphan->publisher;
        self::assertInstanceOf(PublisherFixture::class, $ghost);

        $this->expectException(EntityNotFoundException::class);
        self::assertSame('never read', $ghost->name);
    }

    #[Test]
    public function findOfARowAGhostWaitsForFillsTheGhost(): void
    {
        $veja = $this->session->getRepository(MagazineFixture::class)->find(10);
        self::assertInstanceOf(MagazineFixture::class, $veja);

        $abril = $this->session->getRepository(PublisherFixture::class)->find(1);
        self::assertInstanceOf(PublisherFixture::class, $abril);

        self::assertSame($veja->publisher, $abril);
        self::assertFalse((new \ReflectionClass($abril))->isUninitializedLazyObject($abril));
        self::assertNull($this->session->getRepository(PublisherFixture::class)->find(999), 'a missing row is null, ghost or not');
    }

    /** @return list<string> */
    private function queriesOn(string $table): array
    {
        return array_values(array_filter(
            array_column($this->log->all(), 'sql'),
            static fn(string $sql): bool => str_starts_with(ltrim($sql), 'SELECT') && preg_match("/FROM {$table}\\b/", $sql) === 1,
        ));
    }
}

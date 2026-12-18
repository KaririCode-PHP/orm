<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation;

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Logging\InMemoryQueryLogger;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\AuthorFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\BookFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\ProfileFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\TagFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── EagerLoadingTest ─────────────────────────────────────────────────

/**
 * Relations declared with the #[Relation] type constants, loaded with one
 * batched SELECT per relation on SQLite in memory (SPEC-001 §8).
 */
final class EagerLoadingTest extends TestCase
{
    private InMemoryQueryLogger $log;
    private Connection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->log        = new InMemoryQueryLogger();
        $this->connection = Databases::sqlite($this->log);
        foreach ([
            'CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
            'CREATE TABLE profiles (id INTEGER PRIMARY KEY, author_id INTEGER NOT NULL, bio TEXT NOT NULL)',
            'CREATE TABLE books (id INTEGER PRIMARY KEY, author_id INTEGER NULL, title TEXT NOT NULL)',
            'CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT NOT NULL)',
            'CREATE TABLE book_tags (book_id INTEGER NOT NULL, tag_id INTEGER NOT NULL)',
            "INSERT INTO authors (id, name) VALUES (1, 'Ana'), (2, 'Rui'), (3, 'Iva')",
            "INSERT INTO profiles (id, author_id, bio) VALUES (10, 1, 'bio of Ana'), (11, 3, 'bio of Iva')",
            "INSERT INTO books (id, author_id, title) VALUES (100, 1, 'A1'), (101, 1, 'A2'), (102, 2, 'R1'), (103, NULL, 'Anonymous')",
            "INSERT INTO tags (id, label) VALUES (7, 'poetry'), (8, 'essay')",
            'INSERT INTO book_tags (book_id, tag_id) VALUES (100, 7), (100, 8), (101, 8)',
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $this->session = SessionFactory::create($this->connection);
    }

    #[Test]
    public function hasOneAndHasManyAreFilledWithOneQueryEach(): void
    {
        $authors = $this->authors();
        $this->log->reset();

        $this->session->loadRelations($authors, ['profile', 'books']);

        self::assertSame([
            ['SELECT * FROM profiles WHERE author_id IN (:k_0, :k_1, :k_2)', ['k_0' => 1, 'k_1' => 2, 'k_2' => 3]],
            ['SELECT * FROM books WHERE author_id IN (:k_0, :k_1, :k_2)', ['k_0' => 1, 'k_1' => 2, 'k_2' => 3]],
        ], $this->statements());
        self::assertSame([10, null, 11], array_map(static fn(AuthorFixture $a): ?int => $a->profile?->id, $authors));
        self::assertSame(
            [[100, 101], [102], []],
            array_map(static fn(AuthorFixture $a): array => array_map(static fn(BookFixture $b): int => $b->id, $a->books), $authors),
        );
    }

    #[Test]
    public function belongsToFetchesEachOwnerOnceAndReusesLoadedEntities(): void
    {
        $authors = $this->authors();
        $books   = $this->books();
        $this->log->reset();

        $this->session->loadRelations($books, ['author']);

        self::assertSame(
            [['SELECT * FROM authors WHERE id IN (:k_0, :k_1)', ['k_0' => 1, 'k_1' => 2]]],
            $this->statements(),
            'the two books of author 1 share one key; the book without author adds none',
        );
        self::assertSame([$authors[0], $authors[0], $authors[1], null], array_map(static fn(BookFixture $b): ?AuthorFixture => $b->author, $books));
    }

    #[Test]
    public function relatedEntitiesLoadedTwiceAreTheSameInstances(): void
    {
        $books = $this->books();

        $this->session->loadRelations([$books[0]], ['author']);
        $first = $books[0]->author;
        $this->session->loadRelations([$books[1]], ['author']);

        self::assertNotNull($first);
        self::assertSame($first, $books[1]->author);
        self::assertSame($first, $this->session->getRepository(AuthorFixture::class)->find(1));
    }

    #[Test]
    public function manyToManyJoinsThePivotOnce(): void
    {
        $books = $this->books();
        $this->log->reset();

        $this->session->loadRelations($books, ['tags']);

        self::assertCount(1, $this->statements());
        self::assertSame(
            [['poetry', 'essay'], ['essay'], [], []],
            array_map(static fn(BookFixture $b): array => array_map(static fn(TagFixture $t): string => $t->label, $b->tags), $books),
        );
    }

    #[Test]
    public function aSingleParentIsEnough(): void
    {
        $author = $this->session->getRepository(AuthorFixture::class)->find(3);
        self::assertNotNull($author);

        $this->session->loadRelations([$author], ['profile']);

        self::assertInstanceOf(ProfileFixture::class, $author->profile);
        self::assertSame('bio of Iva', $author->profile->bio);
    }

    /** @return list<AuthorFixture> */
    private function authors(): array
    {
        return array_values(array_filter(array_map(
            fn(int $id): ?AuthorFixture => $this->session->getRepository(AuthorFixture::class)->find($id),
            [1, 2, 3],
        )));
    }

    /** @return list<BookFixture> */
    private function books(): array
    {
        return array_values(array_filter(array_map(
            fn(int $id): ?BookFixture => $this->session->getRepository(BookFixture::class)->find($id),
            [100, 101, 102, 103],
        )));
    }

    /** @return list<array{string, array<int|string, mixed>}> */
    private function statements(): array
    {
        return array_map(
            static fn(array $query): array => [(string) preg_replace('/\s+/', ' ', trim($query['sql'])), $query['bindings']],
            $this->log->all(),
        );
    }
}

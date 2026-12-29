<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository;

use KaririCode\ORM\Core\Query\Scope\ScopeRegistry;
use KaririCode\ORM\Exception\UnsafeQueryException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoFixture;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MinimumStars;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\Repository\MemoFixtureRepository;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\ShortBodyScope;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\StarredScope;
use KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture\CountryFixture;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── GlobalScopeTest ──────────────────────────────────────────────────

/** Conditions that the application adds to the lists of some entities (ADR-009). */
final class GlobalScopeTest extends TestCase
{
    private StarredScope $starred;
    private ScopeRegistry $scopes;
    private Session $session;
    private MemoFixtureRepository $memos;

    protected function setUp(): void
    {
        $connection = Databases::sqlite();
        $connection->execute('CREATE TABLE rp_memos (id INTEGER PRIMARY KEY, body TEXT NOT NULL, star_count INTEGER NOT NULL, deleted_at TEXT NULL)');
        $connection->execute("INSERT INTO rp_memos VALUES (1, 'one', 0, NULL), (2, 'two', 2, NULL), (3, 'a long body', 3, NULL), (4, 'four', 4, '2026-01-01'), (5, 'five', 0, '2026-01-01')");
        $connection->execute('CREATE TABLE wt_countries (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $connection->execute("INSERT INTO wt_countries VALUES (1, 'Brazil')");

        $this->starred = new StarredScope();
        $this->scopes  = new ScopeRegistry([$this->starred]);
        $this->scopes->register(new ShortBodyScope());
        $this->session = SessionFactory::create($connection, scopes: $this->scopes);
        $memos = $this->session->getRepository(MemoFixture::class);
        self::assertInstanceOf(MemoFixtureRepository::class, $memos);
        $this->memos = $memos;
    }

    #[Test]
    public function everyListOfAnEntityItAppliesToIsRestricted(): void
    {
        self::assertSame([2], self::ids($this->memos->findAll()));
        self::assertSame([2], self::ids(array_values(iterator_to_array($this->memos->stream()))));
        self::assertSame([2], self::ids(array_values(iterator_to_array($this->memos->scan()))));
        self::assertSame([2], self::ids($this->memos->paginate(null, 5)->items));
        self::assertSame([4], self::ids($this->memos->onlyTrashed()));
        self::assertSame(1, $this->memos->count());
        self::assertNull($this->memos->findOne(new MinimumStars(3)));
        self::assertCount(1, $this->session->getRepository(CountryFixture::class)->findAll(), 'another entity');
    }

    #[Test]
    public function aReadByIdIsNot(): void
    {
        self::assertSame('one', $this->memos->find(1)?->body);
    }

    #[Test]
    public function oneScopeCanBeLeftOutOfAQuery(): void
    {
        $all = $this->memos->withoutScope(StarredScope::class);

        self::assertSame([1, 2], self::ids($all->findAll()));
        self::assertSame([1, 2, 3], self::ids($all->withoutScope(ShortBodyScope::class)->findAll()));
        self::assertSame([2], self::ids($this->memos->findAll()), 'the repository it came from keeps both');
        self::assertCount(2, $this->scopes->fragmentsFor(MemoFixture::class));
    }

    #[Test]
    public function aScopeWithNothingToAddIsPassedOver(): void
    {
        $this->starred->least = null;

        self::assertSame([1, 2], self::ids($this->memos->findAll()));
    }

    /** Two values under one name: the query would run with one of them. */
    #[Test]
    #[Group('fail-closed')]
    public function twoConditionsThatShareAParameterNameAreRefused(): void
    {
        $this->scopes->register(new StarredScope(9));

        $this->expectException(UnsafeQueryException::class);
        $this->memos->findAll();
    }

    /**
     * @param list<MemoFixture> $memos
     * @return list<int>
     */
    private static function ids(array $memos): array
    {
        return array_map(static fn(MemoFixture $memo): int => $memo->id, $memos);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository;

use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Contract\Specification;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Pagination\CursorPage;
use KaririCode\ORM\Exception\EntityNotFoundByIdException;
use KaririCode\ORM\Exception\InvalidChunkSizeException;
use KaririCode\ORM\Exception\InvalidCursorException;
use KaririCode\ORM\Exception\UnsupportedLockException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoCard;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoFixture;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoRow;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoTrashDate;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MemoTrashLabel;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\MinimumStars;
use KaririCode\ORM\Tests\Integration\Core\Repository\Fixture\Repository\MemoFixtureRepository;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

// ── RepositoryReadsTest ──────────────────────────────────────────────

/** What a repository answers, on SQLite in memory: memos 1 to 4, the last one soft-deleted (SPEC-001 §5). */
final class RepositoryReadsTest extends TestCase
{
    private Connection $connection;
    private Session $session;
    private MemoFixtureRepository $memos;

    protected function setUp(): void
    {
        $this->connection = Databases::sqlite();
        $this->connection->execute('CREATE TABLE rp_memos (id INTEGER PRIMARY KEY, body TEXT NOT NULL, star_count INTEGER NOT NULL, deleted_at TEXT NULL)');
        $this->connection->execute("INSERT INTO rp_memos VALUES (1, 'one', 0, NULL), (2, 'two', 2, NULL), (3, 'three', 3, NULL), (4, 'four', 4, '2026-01-01 00:00:00.000000')");
        $this->session = SessionFactory::create($this->connection);
        $memos = $this->session->getRepository(MemoFixture::class);
        self::assertInstanceOf(MemoFixtureRepository::class, $memos);
        $this->memos = $memos;
    }

    #[Test]
    public function aSpecificationSelectsAndCountsAndADeletedRowIsLeftOut(): void
    {
        self::assertSame([1, 2, 3], self::ids($this->memos->findAll()));
        self::assertSame([2, 3], self::ids($this->memos->findAll(new MinimumStars(2))));
        self::assertSame([3, 2], [$this->memos->count(), $this->memos->count(new MinimumStars(2))]);
        self::assertSame(3, $this->memos->findOne(new MinimumStars(3))?->id);
        self::assertNull($this->memos->findOne(new MinimumStars(4)));
        self::assertSame([2, 3], self::ids($this->memos->starred(2)), 'a query of its own');
    }

    /** @return iterable<string, array{Specification, list<int>}> */
    public static function specificationsWithoutACondition(): iterable
    {
        yield 'alone' => [new MinimumStars(), [1, 2, 3]];
        yield 'with another without one' => [(new MinimumStars())->and(new MinimumStars()), [1, 2, 3]];
        yield 'before a condition' => [(new MinimumStars())->and(new MinimumStars(3)), [3]];
        yield 'after a condition' => [(new MinimumStars(3))->and(new MinimumStars()), [3]];
        yield 'negated' => [(new MinimumStars())->not(), []];
    }

    /** @param list<int> $expected */
    #[Test]
    #[DataProvider('specificationsWithoutACondition')]
    public function aSpecificationWithoutAConditionRestrictsNothing(Specification $specification, array $expected): void
    {
        self::assertSame($expected, self::ids($this->memos->findAll($specification)));
        self::assertSame(count($expected), $this->memos->count($specification));
        self::assertSame(
            $expected,
            self::ids(array_values(array_filter($this->memos->findAll(), $specification->isSatisfiedBy(...)))),
            'the same answer in memory',
        );
    }

    #[Test]
    public function aMissingRowIsNullOrARefusalThatNamesIt(): void
    {
        self::assertNull($this->memos->find(9));

        try {
            $this->memos->get(9);
            self::fail('there is no row 9');
        } catch (EntityNotFoundByIdException $missing) {
            self::assertSame([MemoFixture::class, 9], [$missing->class, $missing->id]);
        }
    }

    #[Test]
    public function theDeletedRowsAreListedOnRequest(): void
    {
        self::assertNull($this->memos->find(4));
        self::assertSame('four', $this->memos->withTrashed()->find(4)?->body);
        self::assertSame(4, $this->memos->withTrashed()->count());
        self::assertSame([4], self::ids($this->memos->onlyTrashed()));
        self::assertSame([], $this->memos->onlyTrashed(new MinimumStars(5)));
        self::assertNull($this->memos->find(4), 'and only on request');
    }

    #[Test]
    public function aStreamGivesEveryRowAndTracksNone(): void
    {
        $bodies = [];
        foreach ($this->memos->stream(new MinimumStars(1)) as $memo) {
            $bodies[] = $memo->body;
            self::assertSame(EntityState::Detached, $this->session->stateOf($memo));
        }

        self::assertSame(['two', 'three'], $bodies);
    }

    #[Test]
    public function aRowBecomesAnObjectOfAnotherClassWithItsDefaults(): void
    {
        self::assertEquals(
            [new MemoCard(2, 2), new MemoCard(3, 3)],
            $this->memos->findAllAs(MemoCard::class, new MinimumStars(2)),
        );
    }

    #[Test]
    public function aClassWithoutAConstructorIsFilledByTheExactNameOfTheColumn(): void
    {
        $row = $this->memos->withTrashed()->findAllAs(MemoRow::class, new MinimumStars(4))[0];

        self::assertSame([4, 'four'], [$row->id, $row->body]);
        self::assertSame([-1, null, 'yellow'], [$row->starCount, $row->deletedAt, $row->colour], 'the others keep their default');
    }

    #[Test]
    public function aNullOfTheRowStaysNullWhereTheClassTakesIt(): void
    {
        self::assertEquals([new MemoTrashDate(3, null)], $this->memos->findAllAs(MemoTrashDate::class, new MinimumStars(3)));
        self::assertEquals([new MemoTrashLabel(3)], $this->memos->findAllAs(MemoTrashLabel::class, new MinimumStars(3)));
    }

    #[Test]
    public function savingWritesANewMemoOnceAndThenItsChanges(): void
    {
        $memo = new MemoFixture('new');
        $this->memos->save($memo);
        $this->session->flush();
        $memo->starCount = 7;
        $this->memos->save($memo);
        $this->session->flush();

        self::assertSame([['body' => 'new', 'star_count' => 7]], $this->connection->fetchAll('SELECT body, star_count FROM rp_memos WHERE id > 4'));

        $this->memos->remove($memo);
        $this->session->flush();
        self::assertSame(3, $this->memos->count());
    }

    #[Test]
    public function thePagesHoldEveryRowOnce(): void
    {
        $first = $this->memos->paginate(null, 2);
        self::assertSame([[1, 2], true], [self::ids($first->items), $first->hasMore]);

        $second = $this->memos->paginate(null, 2, $first->nextCursor);
        self::assertSame([[3], false, null], [self::ids($second->items), $second->hasMore, $second->nextCursor]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[TestWith([['star_count' => 0]])]
    #[TestWith([['id' => 1, 'star_count' => 0]])]
    #[TestWith([['id' => [1]]])]
    #[TestWith([['id' => ['gt' => 0]]])]
    #[TestWith([['id' => null]])]
    #[TestWith([[]])]
    public function aCursorThatIsNotOneOfItsOwnIsRefused(mixed $forged): void
    {
        self::assertIsArray($forged);

        $this->expectException(InvalidCursorException::class);
        /** @var array<string, mixed> $forged */
        $this->memos->paginate(null, 2, CursorPage::encodeCursor($forged));
    }

    #[Test]
    public function aPageAndAScanHoldAtLeastOneRow(): void
    {
        foreach ([fn(): mixed => $this->memos->paginate(null, 0), fn(): mixed => iterator_to_array($this->memos->scan(0))] as $read) {
            try {
                $read();
                self::fail('a size of zero');
            } catch (InvalidChunkSizeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRowLockThatSqliteCannotTakeIsRefused(): void
    {
        $this->connection->beginTransaction();

        $this->expectException(UnsupportedLockException::class);
        $this->memos->lock(1);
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

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ── IdGivenAgainTest ─────────────────────────────────────────────────

/**
 * The database gives the id of a deleted row to another one, as SQLite does
 * without AUTOINCREMENT. The first entity, persisted again, gets a second
 * id, so the first one means it in the keys that were set while it had that
 * row, and the other row in those that were set later.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(IdHistory::class)]
final class IdGivenAgainTest extends ForeignKeyTestCase
{
    private ShelfFixture $shelf;

    /** The one that has the id now. */
    private ShelfFixture $west;

    private VolumeFixture $volume;

    /** Shelf 2, which volume 30 refers to, is deleted, and its id goes to another shelf. */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->volume = $this->found(VolumeFixture::class, 30);
        $this->shelf  = $this->found(ShelfFixture::class, 2);
        self::assertSame($this->shelf, $this->volume->shelf);
        $this->remove($this->shelf);
        $this->persist($this->west = new ShelfFixture('west'));
        self::assertSame(2, $this->west->id);
    }

    // ── The volume moves to the row that has the id ──────────────────────

    /** Its reference was left where it was, so each return of that shelf took the volume along. */
    #[Test]
    public function itStaysWhereItWasMovedToHoweverOftenItsFormerShelfComesBack(): void
    {
        $this->persist($this->shelf);
        self::assertSame(3, $this->key(), 'it followed its shelf');
        $this->volume->shelfId = 2;
        $this->flushOnce();
        $version = $this->volume->version;

        for ($round = 1; $round <= 3; ++$round) {
            $this->remove($this->shelf);
            $this->persist($this->shelf);
            self::assertSame([2, $version], [$this->key(), $this->volume->version], "round {$round}");
        }
    }

    #[Test]
    #[TestWith([false], 'its former shelf stays')]
    #[TestWith([true], 'its former shelf is removed and comes back before it')]
    public function itReturnsToWhereItWasMovedTo(bool $shelfReturns): void
    {
        $this->persist($this->shelf);
        $this->volume->shelfId = 2;
        $this->flushOnce();
        $this->remove($this->volume);
        if ($shelfReturns) {
            $this->remove($this->shelf);
            $this->persist($this->shelf);
        }
        $this->persist($this->volume);

        self::assertSame([2, 2], [$this->key(), $this->volume->shelfId]);
    }

    /** By way of the first shelf: the property of the key held the number still. */
    #[Test]
    public function itCanMoveThereWhileItsFormerShelfIsAway(): void
    {
        foreach ([1, 2] as $id) {
            $this->volume->shelfId = $id;
            $this->flushOnce();
        }
        $this->persist($this->shelf);

        self::assertSame([2, 3], [$this->key(), $this->shelf->id]);
    }

    /** That its removal is asked for once more is not when the shelf lost its row. */
    #[Test]
    public function aSecondRemovalOfItsFormerShelfChangesNothing(): void
    {
        foreach ([1, 2] as $id) {
            $this->volume->shelfId = $id;
            $this->flushOnce();
        }
        $this->remove($this->shelf);
        $this->persist($this->shelf);

        self::assertSame([2, 3], [$this->key(), $this->shelf->id]);
    }

    /** It got its id after the key had been set, and holds the volume only since it was away itself, which is no gain. */
    #[Test]
    public function theOtherShelfDoesNotTakeItAlongWhenThatGetsASecondId(): void
    {
        $this->remove($this->west);
        $this->west->volumes = [$this->volume];
        $this->remove($this->west);
        $this->persist(new ShelfFixture('east'), $this->west);

        self::assertSame([3, 2, null], [$this->west->id, $this->volume->shelfId, $this->key()], 'the database cleared the key with the row of its shelf');
    }

    /** Its key names the other shelf as it is inserted, or read. Its former one holds it only since it was away itself. */
    #[Test]
    #[TestWith([true], 'inserted')]
    #[TestWith([false], 'read')]
    public function oneThatCameWithTheKeyOfTheOtherShelfStaysThere(bool $inserted): void
    {
        if ($inserted) {
            $volume = new VolumeFixture('D');
            $volume->shelfId = 2;
            $this->persist($volume);
        } else {
            $this->connection->execute("INSERT INTO volumes VALUES (31, 2, NULL, 0, 'D')");
            $volume = $this->found(VolumeFixture::class, 31);
        }
        $this->shelf->volumes = [$volume];
        $this->remove($this->shelf);
        $this->persist($this->shelf);

        self::assertSame([31, 3, 2], [$volume->id, $this->shelf->id, $this->row('volumes', 31)['shelf_id']]);
    }

    // ── The volume follows its shelf ─────────────────────────────────────

    #[Test]
    public function oneThatWasNotMovedFollowsItsShelfAsOftenAsThatComesBack(): void
    {
        for ($round = 1; $round <= 3; ++$round) {
            $this->persist($this->shelf);
            self::assertSame([$this->shelf->id, $this->shelf->id], [$this->key(), $this->volume->shelfId], "round {$round}");
            $this->remove($this->shelf);
            $this->persist(new ShelfFixture("room {$round}"));
        }
    }

    /** It comes back last, with a key of two rows ago. */
    #[Test]
    public function oneThatWasAwayMeanwhileFollowsItsShelfToo(): void
    {
        $this->remove($this->volume);
        $this->persist($this->shelf);
        $this->remove($this->shelf);
        $this->persist(new ShelfFixture('east'));
        $this->persist($this->shelf);
        $this->persist($this->volume);

        self::assertSame([$this->shelf->id, $this->shelf->id], [$this->key(), $this->volume->shelfId]);
    }

    /** Each of two shelves gets the id that the other had. */
    #[Test]
    public function volumesFollowTheirShelvesWhenTheseExchangeTheirIds(): void
    {
        $this->persist($this->shelf);
        $first = $this->found(ShelfFixture::class, 1);
        $ofFirst = $this->found(VolumeFixture::class, 10);
        self::assertSame($first, $ofFirst->shelf);
        $this->remove($this->shelf, $this->found(ShelfFixture::class, 2), $first);
        self::assertSame([], $this->ids('shelves'));
        $this->persist($last = new ShelfFixture('east'), new ShelfFixture('attic'), $first, $this->shelf);

        self::assertSame([1, 3, 4], [$last->id, $first->id, $this->shelf->id]);
        self::assertSame([3, 4], [$this->row('volumes', 10)['shelf_id'], $this->key()]);
    }

    // ── Any course of it ─────────────────────────────────────────────────

    /**
     * The volume is moved by its key at some point, to a row that has an id of
     * its former shelf or to one that has not, or is not moved. From then on
     * the two are removed and persisted again in some order.
     */
    #[Test]
    public function theLastMoveDecidesWhateverComesAfterIt(): void
    {
        for ($seed = 1; $seed <= 60; ++$seed) {
            $this->setUp();
            $random = new Randomizer(new Mt19937($seed));
            $this->persist($this->shelf);
            $moved = $random->getInt(0, 3) > 0;
            if ($moved) {
                $this->volume->shelfId = $random->getInt(1, 2);
                $this->flushOnce();
            }
            $expected = $this->volume->shelfId;

            for ($step = 1; $step <= 6; ++$step) {
                $entity = [$this->shelf, $this->volume][$random->getInt(0, 1)];
                $this->remove($entity);
                if ($random->getInt(0, 1) === 1) {
                    $this->persist(new ShelfFixture("seed {$seed}, step {$step}"));
                }
                $this->persist($entity);
                self::assertSame($moved ? $expected : $this->shelf->id, $this->key(), "seed {$seed}, step {$step}");
            }
        }
    }

    private function remove(ShelfFixture|VolumeFixture ...$entities): void
    {
        array_map($this->session->remove(...), $entities);
        $this->flushOnce();
    }

    private function persist(ShelfFixture|VolumeFixture ...$entities): void
    {
        array_map($this->session->persist(...), $entities);
        $this->flushOnce();
    }

    /** The key of the volume in its row. */
    private function key(): mixed
    {
        return $this->row('volumes', $this->volume->id)['shelf_id'];
    }
}

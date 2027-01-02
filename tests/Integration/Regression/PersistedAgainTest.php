<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Exception\PropertyNotWritableException;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── PersistedAgainTest ───────────────────────────────────────────────

/**
 * What brings a removed entity back: persist(), or a relation that gains it. It
 * gets a new row, whose id the rows that refer to it take in the same flush.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(IdHistory::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(UnitOfWork::class)]
final class PersistedAgainTest extends ForeignKeyTestCase
{
    // ── The entity itself ────────────────────────────────────────────────

    #[Test]
    public function persistInsertsItOnceUnderTheParentThatHoldsIt(): void
    {
        $volume = $this->removedVolume();
        $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame([20, 30, $volume->id], $this->ids('volumes'));
        self::assertSame(1, $this->shelfOf($volume));
    }

    /** save() took the row that has its id by now for its own, and wrote over it. */
    #[Test]
    #[TestWith([false], 'no row has its id')]
    #[TestWith([true], 'another row has it')]
    public function saveInsertsItToo(bool $taken): void
    {
        $shelf = $this->removedShelf(2);
        if ($taken) {
            $this->session->persist($other = new ShelfFixture('west'));
            $this->flushOnce();
            self::assertSame($shelf->id, $other->id);
        }
        $this->session->getRepository(ShelfFixture::class)->save($shelf);
        $this->queries->reset();
        $this->session->flush();
        self::assertCount(1, $this->writes());

        self::assertSame(
            $taken ? [1 => 'north', 2 => 'west', 3 => 'south'] : [1 => 'north', 2 => 'south'],
            array_column($this->connection->fetchAll('SELECT id, room FROM shelves ORDER BY id'), 'room', 'id'),
        );
    }

    /** The removal is of a row that is gone; taken back, it leaves the insert alone. */
    #[Test]
    #[TestWith(['persist'])]
    #[TestWith(['save'])]
    public function aSecondRemovalThatIsTakenBackIsOneInsert(string $call): void
    {
        $volume = $this->removedVolume();
        $this->session->remove($volume);
        $call === 'save' ? $this->session->getRepository(VolumeFixture::class)->save($volume) : $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame([20, 30, $volume->id], $this->ids('volumes'));
        self::assertSame([0, 0], [$volume->version, $this->row('volumes', $volume->id)['version']]);
    }

    /** The version of the old row was left in the object, so that each later change was a conflict. */
    #[Test]
    public function itsVersionStartsAgain(): void
    {
        $volume = $this->removedVolume();
        self::assertSame(3, $volume->version);
        $this->session->persist($volume);
        $this->flushOnce();
        self::assertSame([0, 0], [$volume->version, $this->row('volumes', $volume->id)['version']]);

        $volume->title = 'A-2';
        $this->flushOnce();
        self::assertSame(['A-2', 1], [$this->row('volumes', $volume->id)['title'], $volume->version]);
    }

    #[Test]
    public function itIsGuardedAgainstOtherWritersAgain(): void
    {
        $volume = $this->removedVolume();
        $this->session->persist($volume);
        $this->flushOnce();
        $this->connection->execute('UPDATE volumes SET version = 9 WHERE id = :id', ['id' => $volume->id]);
        $this->session->remove($volume);

        $this->expectException(OptimisticLockException::class);
        $this->session->flush();
    }

    #[Test]
    public function aKeyChangedMeanwhileIsKept(): void
    {
        $volume = $this->removedVolume();
        $volume->shelfId = 2;
        $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame(2, $this->shelfOf($volume), 'the shelf that held it gained nothing');
    }

    #[Test]
    public function oneThatNeverHadARowTakesTheKeyOfTheParentThatHoldsIt(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $shelf->volumes = [...$shelf->volumes, $volume = new VolumeFixture('X')];
        $this->session->persist($volume);
        $this->session->remove($volume);
        $this->flushOnce();
        $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame(1, $this->shelfOf($volume));
    }

    #[Test]
    public function itCanBeRemovedAgain(): void
    {
        $volume = $this->removedVolume();
        $this->session->persist($volume);
        $this->flushOnce();
        $this->session->remove($volume);
        $this->flushOnce();

        self::assertSame([20, 30], $this->ids('volumes'));
    }

    // ── A readonly id ────────────────────────────────────────────────────

    /** The INSERT was sent, and then PHP refused to write the id: an Error that said nothing of the entity. */
    #[Test]
    #[Group('fail-closed')]
    public function oneWithAReadonlyIdIsRefusedAtOnce(): void
    {
        $line = $this->line(10);
        $this->session->remove($line);
        $this->flushOnce();
        $cart = $this->cart(2);
        $cart->owner = 'dora';

        try {
            $this->session->persist($line);
            self::fail('An entity that cannot take the id of its row was persisted.');
        } catch (PropertyNotWritableException $refused) {
            self::assertSame([5211, CartLineFixture::class, 'id'], [$refused->getCode(), $refused->class, $refused->property]);
        }
        self::assertSame(EntityState::Detached, $this->session->stateOf($line));
        $this->flushOnce();
        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
        self::assertSame('dora', $this->row('carts', 2)['owner'], 'the other work is not lost');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aCollectionThatGainsOneIsRefusedBeforeAnythingIsWritten(): void
    {
        $line = $this->line(10);
        $this->session->remove($line);
        $this->flushOnce();
        $cart = $this->cart(2);
        $cart->owner = 'dora';
        $lines = [...$cart->lines];
        $cart->lines = [...$lines, $line];
        $this->queries->reset();

        try {
            $this->session->flush();
            self::fail('The flush inserted an entity that cannot take the id of its row.');
        } catch (PropertyNotWritableException) {
            self::assertSame([], $this->writes());
        }
        $cart->lines = $lines;
        $this->flushOnce();
        self::assertSame('dora', $this->row('carts', 2)['owner'], 'nothing was detached');
    }

    /** Such as a constructor that sets it to null, or to an id that the application made. */
    #[Test]
    #[Group('fail-closed')]
    public function aNewEntityWhoseReadonlyIdIsSetIsRefusedAsWell(): void
    {
        $cart = new CartFixture('dora');
        (new \ReflectionProperty($cart, 'id'))->setValue($cart, 9);

        $this->expectException(PropertyNotWritableException::class);
        $this->session->persist($cart);
    }

    /** Its row is there: nothing is inserted, and its id stays. */
    #[Test]
    public function aRemovalThatIsNotFlushedYetCanBeTakenBack(): void
    {
        $line = $this->line(10);
        $this->session->remove($line);
        $this->session->persist($line);
        $line->sku = 'A-2';
        $this->flushOnce();

        self::assertSame([10, 'A-2'], [$line->id, $this->row('cart_lines', 10)['sku']]);
    }

    // ── A relation that gains it ─────────────────────────────────────────

    #[Test]
    #[TestWith([true], 'a new one')]
    #[TestWith([false], 'one with a row')]
    public function aParentThatGainsItLaterInsertsItAsItsOwn(bool $new): void
    {
        $other = $new ? null : $this->found(ShelfFixture::class, 2);
        $volume = $this->removedVolume();
        $other ??= new ShelfFixture('west');
        $other->volumes = [...$other->volumes, $volume];
        $this->session->persist($other);
        $this->flushOnce();
        self::assertSame([20, 30, $volume->id], $this->ids('volumes'));
        self::assertSame($other->id, $this->shelfOf($volume), 'though the first shelf still holds it');

        $volume->title = 'A-2';
        $this->flushOnce();
        self::assertSame([$other->id, 'A-2'], [$this->shelfOf($volume), $this->row('volumes', $volume->id)['title']]);
    }

    /** The volume comes first, so its insert has to wait for the shelf. */
    #[Test]
    public function aNewParentPersistedAfterItGivesItsKey(): void
    {
        $volume = $this->removedVolume();
        $this->session->persist($volume);
        $shelf = new ShelfFixture('west');
        $shelf->volumes = [$volume];
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame($shelf->id, $this->shelfOf($volume));
    }

    #[Test]
    public function theParentThatLetThemGoMayGainThemAgain(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $volumes = [...$shelf->volumes];
        array_map($this->session->remove(...), $volumes);
        $this->flushOnce();
        $shelf->volumes = [];
        $this->session->flush();
        self::assertSame([30], $this->ids('volumes'));

        $volumes[1]->shelfId = 2;
        $shelf->volumes = $volumes;
        $this->flushOnce();
        self::assertSame([30, $volumes[0]->id, $volumes[1]->id], $this->ids('volumes'));
        self::assertSame([1, 1], array_map($this->shelfOf(...), $volumes), 'the side that changed last gives the key');
    }

    /** It lets them go while it is deleted itself. A flush sees that, also one that has nothing to write. */
    #[Test]
    public function soMayAReaderThatIsDeletedMeanwhile(): void
    {
        $reader  = $this->found(ReaderFixture::class, 1);
        $volumes = [...$reader->volumes];
        $this->session->remove($reader);
        $this->flushOnce();
        self::assertSame([10], $this->ids('volumes'));
        $reader->volumes = [];
        $this->flushOnce();

        $reader->volumes = $volumes;
        $this->session->restore($reader);
        $this->flushOnce();
        self::assertSame([10, $volumes[0]->id, $volumes[1]->id], $this->ids('volumes'));
    }

    /** It had let the volume go by the time it was deleted itself, and gains that before it is restored. */
    #[Test]
    public function soMayAReaderThatWasDeletedMeanwhile(): void
    {
        $reader = $this->found(ReaderFixture::class, 1);
        [$first, $second] = [...$reader->volumes];
        $this->session->remove($first);
        $this->flushOnce();
        $reader->volumes = [$second];
        $this->session->remove($reader);
        $this->flushOnce();
        self::assertSame([10], $this->ids('volumes'));

        $reader->volumes = [$first];
        $this->session->restore($reader);
        $this->flushOnce();
        self::assertSame([[10, $first->id], 1], [$this->ids('volumes'), $this->row('volumes', $first->id)['reader_id']]);
    }

    #[Test]
    #[TestWith([1, 30, 3], 'the database gives it another id')]
    #[TestWith([2, 10, 2], 'the database gives it the same id again')]
    public function aReferenceThatGainsItInsertsItAndTakesItsId(int $shelfId, int $volumeId, int $newId): void
    {
        $shelf = $this->removedShelf($shelfId);
        $volume = $this->found(VolumeFixture::class, $volumeId);
        $volume->shelf = $shelf;
        $this->flushOnce();

        self::assertSame($newId, $shelf->id);
        self::assertSame([$newId, $newId], [$this->shelfOf($volume), $volume->shelfId]);
        self::assertCount(2, $this->ids('shelves'));
    }

    // ── What refers to it ────────────────────────────────────────────────

    /** The rows lost their key with the row of the shelf; the objects did not. */
    #[Test]
    #[TestWith(['reference'])]
    #[TestWith(['collection'])]
    public function whatStillRefersToItTakesItsNewId(string $side): void
    {
        $shelf = $this->shelfHeldBy($side);
        $this->session->remove($shelf);
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame(3, $shelf->id);
        self::assertSame([3, 3], [$this->row('volumes', 10)['shelf_id'], $this->found(VolumeFixture::class, 10)->shelfId]);
    }

    #[Test]
    public function aKeyChangedByHandIsNotReplacedByItsNewId(): void
    {
        $shelf = $this->shelfHeldBy('reference');
        $this->session->remove($shelf);
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->found(VolumeFixture::class, 10)->shelfId = 2;
        $this->flushOnce();

        self::assertSame(2, $this->row('volumes', 10)['shelf_id']);
    }

    /** Its reference was left where it was; the key moved before the shelf was removed. */
    #[Test]
    #[TestWith([false], 'the volume stayed')]
    #[TestWith([true], 'the volume was removed, and comes back first')]
    public function aVolumeThatHadMovedIsNotTakenBack(bool $removed): void
    {
        $shelf = $this->shelfHeldBy('reference');
        $volume = $this->found(VolumeFixture::class, 10);
        $volume->shelfId = 2;
        $this->flushOnce();
        array_map($this->session->remove(...), $removed ? [$shelf, $volume] : [$shelf]);
        $this->flushOnce();
        array_map($this->session->persist(...), $removed ? [$volume, $shelf] : [$shelf]);
        $this->flushOnce();

        self::assertSame([2, 2], [$this->shelfOf($volume), $volume->shelfId]);
    }

    /** Its key was that of the old row of a shelf that got another one meanwhile. */
    #[Test]
    public function aVolumeThatComesBackAfterItsShelfTakesTheNewId(): void
    {
        $shelf = $this->shelfHeldBy('reference');
        $volume = $this->found(VolumeFixture::class, 10);
        $this->session->remove($volume);
        $this->session->remove($shelf);
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->flushOnce();
        $this->session->persist($volume);
        $this->flushOnce();

        self::assertSame([3, 3], [$this->shelfOf($volume), $volume->shelfId]);
    }

    /** SQLite gives the highest id once more: to another shelf, which the volume moves to by its key alone. */
    #[Test]
    public function aKeyChangedLaterToAnIdThatItsShelfHadIsKept(): void
    {
        $volume = $this->found(VolumeFixture::class, 30);
        $shelf = $this->removedShelf(2);
        $this->session->persist($other = new ShelfFixture('west'));
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->flushOnce();
        self::assertSame([2, 3, 3], [$other->id, $shelf->id, $this->shelfOf($volume)]);

        $volume->shelfId = 2;
        $this->flushOnce();
        self::assertSame(2, $this->shelfOf($volume));
    }

    /** The volume took 0 for its key, which the shelf has in place of an id. */
    #[Test]
    public function aNewShelfThatIsRemovedBeforeItHasARowLeavesTheKeyAsItWas(): void
    {
        $volume = $this->found(VolumeFixture::class, 10);
        $volume->shelf = $shelf = new ShelfFixture('west');
        $this->session->persist($shelf);
        $this->session->remove($shelf);
        $this->flushOnce();
        self::assertSame([1, 1], [$this->shelfOf($volume), $volume->shelfId]);

        $this->session->persist($shelf);
        $this->flushOnce();
        self::assertSame([3, 3], [$this->shelfOf($volume), $volume->shelfId], 'the reference was a change all the time');
    }

    #[Test]
    #[TestWith(['key'])]
    #[TestWith(['collection'])]
    public function meanwhileAnotherSideMayGiveTheKey(string $side): void
    {
        $volume = $this->found(VolumeFixture::class, 10);
        $volume->shelf = $shelf = new ShelfFixture('west');
        $this->session->persist($shelf);
        $this->session->remove($shelf);
        $other = $this->found(ShelfFixture::class, 2);
        if ($side === 'key') {
            $volume->shelfId = 2;
        } else {
            $other->volumes = [...$other->volumes, $volume];
        }
        $this->flushOnce();

        self::assertSame([2, 2], [$this->shelfOf($volume), $volume->shelfId]);
    }

    // ── A parent that comes back ─────────────────────────────────────────

    /** It holds the volume still; that it gets a row again is no reason to take it from where it went. */
    #[Test]
    #[TestWith([true, 'key'], 'by its key, before the shelf was removed')]
    #[TestWith([false, 'key'], 'by its key, while the shelf was away')]
    #[TestWith([false, 'collection'], 'into another collection, while the shelf was away')]
    public function whatWentToAnotherParentStaysThere(bool $before, string $side): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $other = $this->found(ShelfFixture::class, 2);
        [$moved, $kept] = [...$shelf->volumes];
        self::assertCount(1, [...$other->volumes]);
        if (!$before) {
            $this->session->remove($shelf);
            $this->flushOnce();
        }
        if ($side === 'key') {
            $moved->shelfId = 2;
        } else {
            $other->volumes = [...$other->volumes, $moved];
        }
        $this->flushOnce();
        if ($before) {
            $this->session->remove($shelf);
            $this->flushOnce();
        }
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame([2, $shelf->id], [$this->shelfOf($moved), $this->shelfOf($kept)]);
    }

    /** What the database did with the key of the row, the application did with that of the object. */
    #[Test]
    public function whatHasNoKeyAnyMoreTakesTheNewId(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $volumes = [...$shelf->volumes];
        $this->session->remove($shelf);
        $this->flushOnce();
        $volumes[0]->shelfId = null;
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame([$shelf->id, $shelf->id], array_map($this->shelfOf(...), $volumes));
    }

    /** Another removal is flushed meanwhile, which is no sign that the shelf held the volume before. */
    #[Test]
    public function whatItGainedWhileItWasAwayIsItsOwn(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $volume = $this->found(VolumeFixture::class, 30);
        self::assertCount(2, [...$shelf->volumes]);
        $this->session->remove($shelf);
        $this->flushOnce();
        $shelf->volumes = [...$shelf->volumes, $volume];
        $this->session->remove($this->cart(3));
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame($shelf->id, $this->shelfOf($volume));
    }

    /** It let the volume go meanwhile, as a flush saw, and takes it back from where that went. */
    #[Test]
    public function whatItTakesAgainWhileItIsAwayIsItsOwn(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        [$moved, $kept] = [...$shelf->volumes];
        $this->session->remove($shelf);
        $this->flushOnce();
        $moved->shelfId = 2;
        $shelf->volumes = [$kept];
        $this->flushOnce();

        $shelf->volumes = [$kept, $moved];
        $this->session->persist($shelf);
        $this->flushOnce();
        self::assertSame([$shelf->id, $shelf->id], array_map($this->shelfOf(...), [$moved, $kept]));
    }

    /** It had let them go, but their keys named it still as it was removed: one of them was moved by hand since. */
    #[Test]
    public function whatItsKeyNamedAlreadyIsNoGain(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        [$moved, $kept] = [...$shelf->volumes];
        $shelf->volumes = [];
        $this->session->remove($shelf);
        $this->flushOnce();
        $shelf->volumes = [$moved, $kept];
        $moved->shelfId = 2;
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame([2, $shelf->id], [$this->shelfOf($moved), $this->shelfOf($kept)]);
    }

    #[Test]
    public function aNewOneThatWasRemovedBeforeItsFlushGivesItsKeyLater(): void
    {
        $shelf = new ShelfFixture('west');
        $shelf->volumes = [$volume = new VolumeFixture('X')];
        $this->session->persist($shelf);
        $this->session->remove($shelf);
        $this->flushOnce();
        $this->session->persist($shelf);
        $this->flushOnce();

        self::assertSame([3, 3], [$shelf->id, $this->shelfOf($volume)]);
    }

    /** The volume is let go in the flush that inserts the shelf again. */
    #[Test]
    public function whatItLetsGoAsItComesBackTakesNoKeyFromIt(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        [$gone, $kept] = [...$shelf->volumes];
        $this->session->remove($shelf);
        $this->flushOnce();
        $gone->shelfId = null;
        $this->flushOnce();
        $this->session->persist($shelf);
        $shelf->volumes = [$kept];
        $this->flushOnce();

        self::assertSame([null, $shelf->id], [$this->shelfOf($gone), $this->shelfOf($kept)]);
    }

    /** It had its key by hand from a shelf that is newer than the removal, which was taken for a key of an older row. */
    #[Test]
    public function whatComesBackUnderANewShelfReturnsToTheFirstWhenThatLetsItGo(): void
    {
        $volume = $this->removedVolume();
        $this->session->persist($shelf = new ShelfFixture('west'));
        $this->flushOnce();
        $volume->shelfId = $shelf->id;
        $shelf->volumes = [$volume];
        $this->session->persist($volume);
        $this->flushOnce();
        self::assertSame(3, $this->shelfOf($volume));

        $shelf->volumes = [];
        $this->flushOnce();
        self::assertSame(1, $this->shelfOf($volume), 'the shelf that holds it still');
    }

    /** The key would name a row that the same flush deletes. */
    #[Test]
    #[TestWith([false], 'not persisted since')]
    #[TestWith([true], 'persisted after that')]
    public function oneThatIsOnItsWayOutGivesNoKey(bool $persisted): void
    {
        $volume = $this->found(VolumeFixture::class, 10);
        $shelf = $this->found(ShelfFixture::class, 2);
        $shelf->volumes = [...$shelf->volumes, $volume];
        if ($persisted) {
            $this->session->persist($shelf);
        }
        $this->session->remove($shelf);
        $this->flushOnce();

        self::assertSame([1, 1], [$this->shelfOf($volume), $volume->shelfId]);
    }

    /** As if it had been inserted before: where its key goes with the shelf, so does its row. */
    #[Test]
    public function aNewVolumeThatWasPersistedThroughItIsLeftToTheDatabase(): void
    {
        foreach ([
            'DROP TABLE loans',
            'DROP TABLE volumes',
            'CREATE TABLE volumes (id INTEGER PRIMARY KEY, shelf_id INTEGER NOT NULL REFERENCES shelves (id) ON DELETE CASCADE, reader_id INTEGER NULL, version INTEGER NOT NULL, title TEXT NOT NULL)',
        ] as $sql) {
            $this->connection->execute($sql);
        }
        $shelf = $this->found(ShelfFixture::class, 2);
        $shelf->volumes = [new VolumeFixture('D')];
        $this->session->persist($shelf);
        $this->session->remove($shelf);
        $this->flushOnce();

        self::assertSame([[1], []], [$this->ids('shelves'), $this->ids('volumes')]);
    }

    #[Test]
    #[TestWith([false], 'it let the volume go')]
    #[TestWith([true], 'another shelf holds the volume too')]
    public function butNotOneThatHasLeftIt(bool $other): void
    {
        $shelf = $this->found(ShelfFixture::class, 2);
        $volume = new VolumeFixture('D');
        $shelf->volumes = [$volume];
        $this->session->persist($shelf);
        if ($other) {
            $this->found(ShelfFixture::class, 1)->volumes = [$volume];
        } else {
            $shelf->volumes = [];
        }
        $this->session->remove($shelf);
        $this->flushOnce();

        self::assertSame($other ? [1, 1] : [null, null], [$this->shelfOf($volume), $volume->shelfId]);
    }

    // ── A whole aggregate ────────────────────────────────────────────────

    #[Test]
    #[TestWith([false], 'removed at once')]
    #[TestWith([true], 'its volumes first')]
    public function anAggregatePersistedAgainBringsAllThatItHolds(bool $volumesFirst): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        $volumes = [...$shelf->volumes];
        array_map($this->session->remove(...), $volumes);
        if ($volumesFirst) {
            $this->flushOnce();
        }
        $this->session->remove($shelf);
        $this->flushOnce();
        self::assertSame([[2], [30]], [$this->ids('shelves'), $this->ids('volumes')]);

        $this->session->persist($shelf);
        $this->flushOnce();
        self::assertSame([2, $shelf->id], $this->ids('shelves'));
        self::assertSame([30, $volumes[0]->id, $volumes[1]->id], $this->ids('volumes'));
        self::assertSame([$shelf->id, $shelf->id], array_map($this->shelfOf(...), $volumes));
    }

    /** Volume 10, whose removal was flushed while the first shelf holds it. */
    private function removedVolume(): VolumeFixture
    {
        [$volume] = [...$this->found(ShelfFixture::class, 1)->volumes];
        $this->session->remove($volume);
        $this->flushOnce();
        self::assertSame([20, 30], $this->ids('volumes'));

        return $volume;
    }

    private function removedShelf(int $id): ShelfFixture
    {
        $shelf = $this->found(ShelfFixture::class, $id);
        $this->session->remove($shelf);
        $this->flushOnce();

        return $shelf;
    }

    /** The first shelf, with volume 10 in memory, held from one side. */
    private function shelfHeldBy(string $side): ShelfFixture
    {
        $volume = $this->found(VolumeFixture::class, 10);
        $shelf = $this->found(ShelfFixture::class, 1);
        if ($side === 'reference') {
            self::assertSame($shelf, $volume->shelf);
        } else {
            $volume->shelf = null;
            self::assertContains($volume, [...$shelf->volumes]);
        }

        return $shelf;
    }

    private function shelfOf(VolumeFixture $volume): mixed
    {
        return $this->row('volumes', $volume->id)['shelf_id'];
    }
}

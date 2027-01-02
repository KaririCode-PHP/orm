<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Contract\FlushListener;
use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\EntityNotFoundByIdException;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Session;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── RemovedEntityTest ────────────────────────────────────────────────

/** An entity that was removed stays removed while the application goes on holding it: no later flush inserts it again. */
#[CoversClass(IdHistory::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(UnitOfWork::class)]
final class RemovedEntityTest extends ForeignKeyTestCase
{
    // ── Each kind of relation ────────────────────────────────────────────

    #[Test]
    #[TestWith([false], 'remove()')]
    #[TestWith([true], 'forceDelete()')]
    public function aCollectionThatHoldsItDoesNotBringItBack(bool $force): void
    {
        $cart = $this->cart(1);
        [$line] = [...$cart->lines];
        $force ? $this->session->forceDelete($line) : $this->session->remove($line);
        $this->flushOnce();

        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
        self::assertSame([$line], [...$cart->lines], 'the objects are left as they are');
    }

    #[Test]
    public function aHasOneThatHoldsItDoesNotBringItBack(): void
    {
        $student = $this->found(StudentFixture::class, 1);
        $student->locker = $this->found(LockerFixture::class, 1);
        $this->flushOnce();
        $this->session->remove($student->locker);
        $this->flushOnce();

        self::assertSame([], $this->ids('lockers'));
    }

    #[Test]
    #[TestWith([true], 'read before')]
    #[TestWith([false], 'not read yet')]
    public function aReferenceThatHoldsItDoesNotBringItBack(bool $read): void
    {
        $shelf = $this->found(VolumeFixture::class, 10)->shelf;
        self::assertNotNull($shelf);
        self::assertSame(!$read, (new \ReflectionClass($shelf))->isUninitializedLazyObject($read ? $this->read($shelf) : $shelf));
        $this->session->remove($shelf);
        $this->flushOnce();

        self::assertSame([2], $this->ids('shelves'));
    }

    #[Test]
    public function anIdThatTheApplicationGaveDoesNotBringItBack(): void
    {
        $this->connection->execute("INSERT INTO sponsors VALUES ('acme', 'Acme')");
        $student = $this->found(StudentFixture::class, 1);
        $student->sponsor = $this->session->getRepository(SponsorFixture::class)->find('acme');
        $this->flushOnce();
        self::assertNotNull($student->sponsor);
        $student->sponsorId = null;
        $this->session->remove($student->sponsor);
        $this->flushOnce();

        self::assertSame([], $this->ids('sponsors'));
    }

    /** Its id of two columns was no sign that it is known, so it was inserted over its own row. */
    #[Test]
    public function aSoftDeletedEntityOfTwoIdsIsNotInsertedOverItsRow(): void
    {
        [$slot] = [...$this->found(ShelfFixture::class, 1)->slots];
        $this->session->remove($slot);
        $this->flushOnce();

        self::assertSame([1 => false, 2 => true], array_map(is_null(...), array_column($this->connection->fetchAll('SELECT position, deleted_at FROM slots'), 'deleted_at', 'position')));
    }

    // ── When the relation came to hold it ────────────────────────────────

    #[Test]
    public function aCollectionThatGainedItBeforeTheFlushDoesNotBringItBack(): void
    {
        [$line] = [...$this->cart(1)->lines];
        $this->session->remove($line);
        $this->cart(2)->lines = [...$this->cart(2)->lines, $line];
        $this->flushOnce();

        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
    }

    #[Test]
    public function aParentInsertedByTheSameFlushDoesNotBringItBack(): void
    {
        $cart = new CartFixture('dora');
        $cart->lines = [$line = $this->line(10)];
        $this->session->persist($cart);
        $this->session->remove($line);
        $this->flushOnce();

        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
        self::assertSame([1, 2, 3, $cart->id], $this->ids('carts'));
    }

    #[Test]
    public function aParentPersistedWhileTheFlushRunsDoesNotBringItBack(): void
    {
        $cart = new CartFixture('dora');
        $cart->lines = [$line = $this->line(10)];
        $listener = new class ($this->session, $cart) implements FlushListener {
            public function __construct(private readonly Session $session, private readonly CartFixture $cart) {}

            #[\Override]
            public function preFlush(array $changes): void
            {
                $this->session->persist($this->cart);
            }

            #[\Override]
            public function postFlush(array $changes): void {}
        };
        $this->session->addFlushListener($listener);
        $this->session->remove($line);
        $this->session->flush();
        $this->session->removeFlushListener($listener);
        $this->flushOnce();

        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
        self::assertSame([1, 2, 3, $cart->id], $this->ids('carts'));
    }

    // ── How it was removed, and what happens to the holder ───────────────

    #[Test]
    public function whatTheCascadeOfOneParentRemovedIsNotBroughtBackByAnother(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        self::assertCount(2, [...$shelf->volumes]);
        $this->session->remove($this->found(ReaderFixture::class, 1));
        $this->flushOnce();

        self::assertSame([10], $this->ids('volumes'));
    }

    #[Test]
    #[TestWith(['persist'])]
    #[TestWith(['save'])]
    public function keepingTheHolderDoesNotBringItBack(string $call): void
    {
        $cart = $this->cart(1);
        [$line] = [...$cart->lines];
        $this->session->remove($line);
        $this->flushOnce();
        $cart->owner = 'dora';
        $call === 'save' ? $this->session->getRepository(CartFixture::class)->save($cart) : $this->session->persist($cart);
        $this->flushOnce();

        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
        self::assertSame('dora', $this->row('carts', 1)['owner']);
    }

    #[Test]
    public function aHolderThatIsRestoredDoesNotBringItBack(): void
    {
        $reader = $this->found(ReaderFixture::class, 1);
        self::assertCount(2, [...$reader->volumes]);
        $this->session->remove($reader);
        $this->flushOnce();
        $this->session->restore($reader);
        $this->flushOnce();

        self::assertSame([10], $this->ids('volumes'));
        self::assertNull($this->row('readers', 1)['deleted_at']);
    }

    /** The volume had gone to another reader, and was removed while the first one was only marked. */
    #[Test]
    public function aHolderRestoredAfterItWasRemovedDoesNotBringItBackEither(): void
    {
        $this->connection->execute("INSERT INTO readers VALUES (2, 'bia', NULL)");
        $reader = $this->found(ReaderFixture::class, 1);
        [$volume] = [...$reader->volumes];
        $volume->readerId = 2;
        $this->flushOnce();
        foreach ([$reader, $volume] as $removed) {
            $this->session->remove($removed);
            $this->flushOnce();
        }
        $this->session->restore($reader);
        $this->flushOnce();

        self::assertSame([10], $this->ids('volumes'));
    }

    #[Test]
    public function oneRemovedLaterDoesNotBringBackTheFirst(): void
    {
        $shelf = $this->found(ShelfFixture::class, 1);
        foreach ([...$shelf->volumes] as $volume) {
            $this->session->remove($volume);
            $this->flushOnce();
        }

        self::assertSame([30], $this->ids('volumes'));
    }

    // ── Removed once more ────────────────────────────────────────────────

    /** Its DELETE finds no row, which was taken for a change of another writer: the volumes are versioned. */
    #[Test]
    #[TestWith([true], 'with the reader, whose removal carries over to it')]
    #[TestWith([false], 'by name')]
    public function thatItsRowIsGoneIsNoConflict(bool $withTheReader): void
    {
        $reader = $this->found(ReaderFixture::class, 1);
        [$volume] = [...$reader->volumes];
        $this->session->remove($volume);
        $this->flushOnce();
        $this->session->remove($withTheReader ? $reader : $volume);
        $this->flushOnce();

        self::assertSame($withTheReader ? [10] : [10, 30], $this->ids('volumes'));
    }

    #[Test]
    public function aSoftDeleteThatCarriesOverToItIsNoConflictEither(): void
    {
        $logbook = $this->found(LogbookFixture::class, 1);
        [$entry] = [...$logbook->entries];
        $this->session->forceDelete($entry);
        $this->flushOnce();
        $this->session->remove($logbook);
        $this->flushOnce();

        self::assertNotNull($this->row('logbooks', 1)['deleted_at']);
        self::assertSame([2], $this->ids('log_entries'));
        self::assertNotNull($this->row('log_entries', 2)['deleted_at']);
    }

    #[Test]
    public function aRowThatAnotherWriterDeletedIsAConflictStill(): void
    {
        $volume = $this->found(VolumeFixture::class, 10);
        $this->connection->execute('DELETE FROM volumes WHERE id = 10');
        $this->session->remove($volume);

        $this->expectException(OptimisticLockException::class);
        $this->session->flush();
    }

    /** One statement inserts both, and the unit of work went on taking them for entities without a row: no DELETE was sent. */
    #[Test]
    public function valuesThatAreInsertedTogetherAgainCanBeRemovedAgain(): void
    {
        $labels = [new LabelFixture('a', 'fragile'), new LabelFixture('b', 'heavy')];
        for ($round = 1; $round <= 2; ++$round) {
            array_map($this->session->persist(...), $labels);
            $this->flushOnce();
            self::assertSame(['a', 'b'], $this->ids('labels'), "round {$round}");
            array_map($this->session->remove(...), $labels);
            $this->flushOnce();
            self::assertSame([], $this->ids('labels'), "round {$round}");
        }
    }

    /** SQLite gives the highest id once more. The DELETE for the old shelf took the row of the new one. */
    #[Test]
    #[TestWith([false], 'remove()')]
    #[TestWith([true], 'forceDelete()')]
    public function theRowThatHasItsIdByNowStays(bool $force): void
    {
        $shelf = $this->found(ShelfFixture::class, 2);
        $this->session->remove($shelf);
        $this->flushOnce();
        $this->session->persist($other = new ShelfFixture('west'));
        $this->flushOnce();
        self::assertSame($shelf->id, $other->id);
        $force ? $this->session->forceDelete($shelf) : $this->session->remove($shelf);
        $this->flushOnce();

        self::assertSame('west', $this->row('shelves', 2)['room']);
        self::assertSame($other, $this->found(ShelfFixture::class, 2), 'it is the one that the session knows');
    }

    #[Test]
    public function norIsItMarkedAsDeleted(): void
    {
        $reader = $this->found(ReaderFixture::class, 1);
        $this->session->forceDelete($reader);
        $this->flushOnce();
        $this->session->persist($other = new ReaderFixture('bia'));
        $this->flushOnce();
        self::assertSame($reader->id, $other->id);
        $this->session->remove($reader);
        $this->flushOnce();

        self::assertNull($this->row('readers', 1)['deleted_at']);
        self::assertNotNull($reader->deletedAt, 'the object says what was asked for');
    }

    // ── Restored ─────────────────────────────────────────────────────────

    /** It was told that it is restored, its changes were lost from then on, and a row that has its id by now took them. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([false], 'no row has its id')]
    #[TestWith([true], 'another row has it')]
    public function aRowThatIsGoneCannotBeRestored(bool $taken): void
    {
        $reader = $this->found(ReaderFixture::class, 1);
        $this->session->forceDelete($reader);
        $this->flushOnce();
        foreach ($taken ? [$other = new ReaderFixture('bia')] : [] as $other) {
            $this->session->persist($other);
            $this->flushOnce();
            $this->session->remove($other);
            $this->flushOnce();
        }

        try {
            $this->session->restore($reader);
            self::fail('A row that is not there was restored.');
        } catch (EntityNotFoundByIdException $refused) {
            self::assertSame([ReaderFixture::class, 1], [$refused->class, $refused->id]);
        }
        self::assertSame(EntityState::Detached, $this->session->stateOf($reader));
        $this->flushOnce();
        self::assertSame($taken ? [['name' => 'bia', 'marked' => 1]] : [], $this->connection->fetchAll('SELECT name, deleted_at IS NOT NULL AS marked FROM readers'));
    }

    /** persist() gives it a row, so there is something to restore. */
    #[Test]
    public function oneThatIsPersistedAgainMayBeRestoredInTheSameFlush(): void
    {
        $entry = $this->found(LogEntryFixture::class, 1);
        $this->session->forceDelete($entry);
        $this->flushOnce();
        $this->session->persist($entry);
        $this->session->restore($entry);
        $this->flushOnce();

        self::assertSame(['logbook_id' => 1, 'deleted_at' => null], array_intersect_key($this->row('log_entries', 1), ['logbook_id' => true, 'deleted_at' => true]));
    }

    // ── One that never had a row ─────────────────────────────────────────

    /** It failed as a conflict: nobody else had written anything. */
    #[Test]
    public function aNewVersionedEntityMayBeRemovedBeforeTheFlush(): void
    {
        $volume = new VolumeFixture('X');
        $this->session->persist($volume);
        $this->session->remove($volume);
        $this->flushOnce();

        self::assertSame([10, 20, 30], $this->ids('volumes'));
    }

    /** So did one that nobody had persisted. Its DELETE was sent for the id 0. */
    #[Test]
    #[TestWith([true], 'with the reader that holds it')]
    #[TestWith([false], 'by itself')]
    public function norIsOneThatNobodyPersistedAConflict(bool $withTheReader): void
    {
        $volume = new VolumeFixture('X');
        $reader = $this->found(ReaderFixture::class, 1);
        $reader->volumes = [$volume];
        $this->session->remove($withTheReader ? $reader : $volume);
        $this->queries->reset();
        $this->session->flush();

        self::assertCount($withTheReader ? 1 : 0, $this->writes(), 'the mark of the reader');
        self::assertSame([10, 20, 30], $this->ids('volumes'));
    }

    /**
     * A limit (SPEC-001 §8.5): the application gives the id, so nothing tells an entry that is new from one whose row
     * another writer deleted, and that is a conflict.
     */
    #[Test]
    public function oneWithAVersionAndAnIdOfTheApplicationIsAConflictUnlessItLeavesItsHolder(): void
    {
        $logbook = $this->found(LogbookFixture::class, 1);
        $logbook->entries = [new LogEntryFixture(id: 9, logbookId: 1, body: 'new')];
        $this->session->remove($logbook);
        try {
            $this->session->flush();
            self::fail('the entry was taken for a new one');
        } catch (OptimisticLockException $conflict) {
            self::assertSame([LogEntryFixture::class, 9], [$conflict->entityClass, $conflict->id]);
        }

        $logbook = $this->found(LogbookFixture::class, 1);
        $logbook->entries = [];
        $this->session->remove($logbook);
        $this->flushOnce();
        self::assertNotNull($this->row('logbooks', 1)['deleted_at']);
    }

    /** Its removal is taken back, and the volume is as new as it was. */
    #[Test]
    public function itIsInsertedWhenTheReaderIsKeptAfterAll(): void
    {
        $volume = new VolumeFixture('X');
        $reader = $this->found(ReaderFixture::class, 1);
        $reader->volumes = [$volume];
        $this->session->remove($reader);
        $this->session->persist($reader);
        $this->flushOnce();

        self::assertSame(['X', 1], [$this->row('volumes', 31)['title'], $this->row('volumes', 31)['reader_id']]);
    }

    /** Its DELETE took the row that has the id which the application gave to the new one. */
    #[Test]
    public function aNewEntityWithTheIdOfARowIsRemovedWithoutThatRow(): void
    {
        $copy = new ShelfFixture('west');
        $copy->id = 2;
        $this->session->persist($copy);
        $this->session->remove($copy);
        $this->flushOnce();

        self::assertSame('south', $this->row('shelves', 2)['room']);
    }

    #[Test]
    public function aNewEntityRemovedBeforeTheFlushIsNotInsertedByTheNextOne(): void
    {
        $cart = $this->cart(1);
        $cart->lines = [...$cart->lines, $line = new CartLineFixture('X')];
        $this->session->persist($line);
        $this->session->remove($line);
        $this->flushOnce();

        self::assertSame([10, 20, 30, 40], $this->ids('cart_lines'));
    }

    /** The second flush refused it as a new entity that nobody had persisted. */
    #[Test]
    public function aRelationWithoutCascadeMayHoldIt(): void
    {
        $line = $this->line(10);
        $line->cart = new CartFixture('dora');
        $this->session->persist($line->cart);
        $this->session->remove($line->cart);
        $this->flushOnce();

        self::assertSame([1, 2, 3], $this->ids('carts'));
    }

    private function read(ShelfFixture $shelf): ShelfFixture
    {
        self::assertSame('north', $shelf->room);

        return $shelf;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\EntityState;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\RemarkFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── CascadeReachTest ─────────────────────────────────────────────────

/** A removal carries over to the children that the parent has, and not to one that its collection still holds after it went to another. */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(UnitOfWork::class)]
final class CascadeReachTest extends ForeignKeyTestCase
{
    // ── One that went elsewhere ──────────────────────────────────────────

    /** @return iterable<string, array{\Closure(self, CartLineFixture): mixed, int|null, bool}> how it goes, the cart that it is in then, and whether a flush sees it before the removal */
    public static function waysOutOfTheCart(): iterable
    {
        $ways = [
            'to another by its key'              => [static fn(self $test, CartLineFixture $line): int => $line->cartId = 2, 2],
            'to another by its reference'        => [static fn(self $test, CartLineFixture $line): mixed => $line->cart = $test->cart(2), 2],
            'to none by its key'                 => [static fn(self $test, CartLineFixture $line): mixed => $line->cartId = null, null],
            'to none by its reference'           => [static fn(self $test, CartLineFixture $line): mixed => $line->cart = null, null],
            'to another that its collection has' => [static fn(self $test, CartLineFixture $line): array => $test->cart(2)->lines = [...$test->cart(2)->lines, $line], 2],
        ];
        foreach ($ways as $name => [$go, $cart]) {
            yield "{$name}, flushed" => [$go, $cart, true];
        }
        array_pop($ways);   // what only the other's collection says is not known before a flush
        foreach ($ways as $name => [$go, $cart]) {
            yield "{$name}, pending" => [$go, $cart, false];
        }
    }

    /** It was deleted with the cart that it had left. */
    #[Test]
    #[DataProvider('waysOutOfTheCart')]
    public function aLineThatLeftTheCartIsKept(\Closure $go, ?int $cart, bool $flushed): void
    {
        foreach ([[true, false], [true, true], [false, false], [false, true]] as [$read, $force]) {
            $this->setUp();
            $left = $this->cart(1);
            self::assertCount($read ? 1 : 0, $read ? [...$left->lines] : []);
            $line = $this->line(10);
            self::assertSame(1, $line->cart?->id);
            $go($this, $line);
            if ($flushed) {
                $this->flushOnce();
            }
            $force ? $this->session->forceDelete($left) : $this->session->remove($left);
            $this->flushOnce();

            self::assertSame([[2, 3], $cart], [$this->ids('carts'), $this->cartOf(10)], ($read ? 'read' : 'not read') . ($force ? ', forceDelete()' : ', remove()'));
            self::assertSame(EntityState::Managed, $this->session->stateOf($line));
        }
    }

    /**
     * It has no row that names a cart, but its reference says which one it goes to.
     *
     * @param list<int> $carts
     */
    #[Test]
    #[TestWith([1, 2, [2, 3], 2], 'to another cart')]
    #[TestWith([1, 1, [2, 3], null], 'to the one that is removed')]
    #[TestWith([1, null, [2, 3], null], 'to none, so that the collection decides')]
    public function aNewLineGoesWhereItsReferenceSays(int $held, ?int $named, array $carts, ?int $cart): void
    {
        $line = new CartLineFixture('X');
        $this->cart($held)->lines = [...$this->cart($held)->lines, $line];
        $this->session->persist($line);
        $line->cart = $named === null ? null : $this->cart($named);
        $this->session->remove($this->cart($held));
        $this->flushOnce();

        self::assertSame($carts, $this->ids('carts'));
        self::assertSame($cart === null ? [20, 30, 40] : [20, 30, 40, $line->id ?? null], $this->ids('cart_lines'));
        self::assertSame($cart, $cart === null ? null : $this->cartOf($line->id));
    }

    #[Test]
    #[TestWith([true], 'flushed')]
    #[TestWith([false], 'pending')]
    public function aLockerThatWentToAnotherStudentIsKept(bool $flushed): void
    {
        $pupil = $this->found(PupilFixture::class, 1);
        $pupil->locker = $locker = $this->found(LockerFixture::class, 1);
        $locker->studentId = 2;
        if ($flushed) {
            $this->flushOnce();
        }
        $this->connection->execute('DELETE FROM enrollments');
        $this->session->remove($pupil);
        $this->flushOnce();

        self::assertSame([[2], 2], [$this->ids('students'), $this->row('lockers', 1)['student_id']]);
    }

    /** The video has the id of the photo, so only the type tells them apart. */
    #[Test]
    #[TestWith([true], 'flushed')]
    #[TestWith([false], 'pending')]
    public function aRemarkThatWentToAVideoOfTheSameIdIsKept(bool $flushed): void
    {
        $exhibit = $this->found(ExhibitFixture::class, 1);
        [$remark] = [...$exhibit->remarks];
        self::assertInstanceOf(RemarkFixture::class, $remark);
        $remark->remarkableType = 'video';
        if ($flushed) {
            $this->flushOnce();
        }
        $this->session->remove($exhibit);
        $this->flushOnce();

        self::assertSame([1, 2], $this->ids('remarks'));
        self::assertSame([[2], 'video'], [$this->ids('photos'), $this->row('remarks', 2)['remarkable_type']]);
    }

    /** The cart gave it the key that the row had already, in a flush that had nothing to write and did not forget that. */
    #[Test]
    public function aLineThatLeavesAfterAFlushWithoutWritesIsKept(): void
    {
        $cart = $this->cart(1);
        [$line] = [...$cart->lines];
        foreach ([null, 1] as $key) {
            $line->cart = null;
            $line->cartId = $key;
            $this->flushOnce();
        }
        $line->cart = $cart;
        $this->queries->reset();
        $this->session->flush();
        self::assertSame([], $this->writes());

        $line->cartId = 2;
        $this->session->remove($cart);
        $this->flushOnce();
        self::assertSame(2, $this->cartOf(10));
    }

    // ── What is gone ─────────────────────────────────────────────────────

    /** The volume has no row to lose, so the reader that had it has no say in where it comes back. */
    #[Test]
    #[TestWith([false], 'remove()')]
    #[TestWith([true], 'forceDelete()')]
    public function aDeletedVolumeThatAShelfGainsComesBackThere(bool $force): void
    {
        [$reader, $shelf] = [$this->found(ReaderFixture::class, 1), $this->found(ShelfFixture::class, 2)];
        [$volume] = [...$reader->volumes];
        $this->session->remove($volume);
        $this->flushOnce();
        $volume->readerId = null;
        $shelf->volumes = [...$shelf->volumes, $volume];
        $force ? $this->session->forceDelete($reader) : $this->session->remove($reader);
        $this->flushOnce();

        self::assertSame(2, $this->row('volumes', $volume->id)['shelf_id']);
    }

    /** What it took along went in the first removal. */
    #[Test]
    #[TestWith([true], 'an earlier flush deleted it')]
    #[TestWith([false], 'it never had a row')]
    public function aCartThatIsRemovedTwiceReachesNothingMore(bool $hadRow): void
    {
        $cart = $hadRow ? $this->cart(1) : new CartFixture('caio');
        $this->session->persist($cart);
        $cart->lines = [...$cart->lines, $line = new CartLineFixture('X')];
        $this->session->remove($cart);
        $this->session->persist($line);
        $this->flushOnce();
        self::assertNull($this->cartOf($line->id));

        $this->session->remove($cart);
        $this->flushOnce();
        self::assertContains($line->id, $this->ids('cart_lines'));
        self::assertSame(EntityState::Managed, $this->session->stateOf($line));
    }

    // ── What the parent has ──────────────────────────────────────────────

    #[Test]
    public function whatIsStillInTheCartGoesWithItAlsoWhenItWasChanged(): void
    {
        [$line] = [...$this->cart(1)->lines];
        $line->sku = 'A-2';
        $this->session->remove($this->cart(1));
        $this->flushOnce();

        self::assertSame([20, 30, 40], $this->ids('cart_lines'));
    }

    #[Test]
    public function aLineThatTheCartGainedGoesWithIt(): void
    {
        $cart = $this->cart(1);
        $cart->lines = [...$cart->lines, $this->line(20), new CartLineFixture('X')];
        $this->session->remove($cart);
        $this->flushOnce();

        self::assertSame([30, 40], $this->ids('cart_lines'));
    }

    /** The key was changed by hand to the id of a row that is newer than the last change a flush saw. */
    #[Test]
    public function aLockerThatIsGivenToANewPupilGoesWithThatOne(): void
    {
        $this->session->remove($this->cart(3));
        $this->flushOnce();
        $pupil = new PupilFixture('caio');
        $this->session->persist($pupil);
        $this->flushOnce();
        $pupil->locker = $this->found(LockerFixture::class, 1);
        $pupil->locker->studentId = $pupil->id;
        $this->session->remove($pupil);
        $this->flushOnce();

        self::assertSame([[1, 2], []], [$this->ids('students'), $this->ids('lockers')]);
    }

    #[Test]
    public function aLockerAndARemarkThatNobodyMovedGoWithTheirHolder(): void
    {
        $pupil = $this->found(PupilFixture::class, 1);
        $pupil->locker = $this->found(LockerFixture::class, 1);
        $this->connection->execute('DELETE FROM enrollments');
        $this->session->remove($pupil);
        $this->session->remove($this->found(ExhibitFixture::class, 1));
        $this->flushOnce();

        self::assertSame([[], [1]], [$this->ids('lockers'), $this->ids('remarks')]);
    }

    /** The key is not on the sponsor, so nothing says that it is another's. */
    #[Test]
    public function aReferenceThatCascadesReachesWhatItHolds(): void
    {
        $this->connection->execute("INSERT INTO sponsors VALUES ('acme', 'Acme'), ('bolt', 'Bolt')");
        $this->connection->execute("UPDATE students SET sponsor_id = 'acme' WHERE id = 2");
        $pupil = $this->found(PupilFixture::class, 2);
        $pupil->sponsor = $this->session->getRepository(SponsorFixture::class)->find('bolt');
        $this->session->remove($pupil);
        $this->flushOnce();

        self::assertSame([[1], ['acme']], [$this->ids('students'), $this->ids('sponsors')]);
    }

    /** What another parent removes is its own, also when the line comes back and goes to a third. */
    #[Test]
    public function aRemovalTakenBackLeavesTheLineToItsNextCart(): void
    {
        $cart = $this->cart(1);
        [$line] = [...$cart->lines];
        $this->session->remove($cart);
        $this->session->persist($line);
        $line->cartId = 3;
        $this->flushOnce();

        self::assertSame([[2, 3], 3], [$this->ids('carts'), $this->cartOf(10)]);
    }

    // ── The cascade of a soft delete ─────────────────────────────────────

    /** It was marked as deleted with the logbook that it had left. */
    #[Test]
    #[TestWith([true, true], 'flushed, from a collection that was read')]
    #[TestWith([true, false], 'flushed, from one that was not')]
    #[TestWith([false, true], 'pending, from a collection that was read')]
    #[TestWith([false, false], 'pending, from one that was not')]
    public function anEntryThatWentToAnotherLogbookIsNotMarked(bool $flushed, bool $read): void
    {
        $logbook = $this->found(LogbookFixture::class, 1);
        self::assertCount($read ? 2 : 0, $read ? [...$logbook->entries] : []);
        $this->found(LogEntryFixture::class, 1)->logbookId = 2;
        if ($flushed) {
            $this->flushOnce();
        }
        $this->session->remove($logbook);
        $this->flushOnce();

        self::assertSame([1 => false, 2 => true], $this->marked('log_entries'));
        self::assertSame([1 => true, 2 => false], $this->marked('logbooks'));
    }

    /** ADR-010: it is read then, as by the cascade of a remove. */
    #[Test]
    public function theEntriesAreMarkedAlsoWhenNobodyReadThem(): void
    {
        $this->session->remove($this->found(LogbookFixture::class, 1));
        $this->flushOnce();

        self::assertSame([1 => true, 2 => true], $this->marked('log_entries'));
    }

    /** @return array<array-key, bool> by id, whether the row is marked as deleted */
    private function marked(string $table): array
    {
        return array_map(static fn(mixed $at): bool => $at !== null, array_column($this->connection->fetchAll("SELECT id, deleted_at FROM {$table} ORDER BY id"), 'deleted_at', 'id'));
    }
}

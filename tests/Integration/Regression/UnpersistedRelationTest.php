<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\NewEntityNotPersistedException;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── UnpersistedRelationTest ──────────────────────────────────────────

/**
 * A relation that does not cascade persist, and holds an entity that has no
 * row and gets none: the flush is refused before it writes anything, because
 * what the relation says would be lost (SPEC-001 §8.4).
 */
#[CoversClass(IdHistory::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(UnitOfWork::class)]
final class UnpersistedRelationTest extends ForeignKeyTestCase
{
    // ── Refused ──────────────────────────────────────────────────────────

    /** The row took the id of the one that is gone, or the foreign key failed. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([false], 'by one with a row')]
    #[TestWith([true], 'by a new one')]
    public function aReferenceToOneWhoseRowIsGone(bool $new): void
    {
        $gone = $this->cart(3);
        $this->session->remove($gone);
        $this->flushOnce();
        $line = $new ? new CartLineFixture('X') : $this->line(20);
        $line->cart = $gone;
        $this->session->persist($line);
        $this->assertRefused(CartLineFixture::class, 'cart');

        $line->cart = $this->cart(1);
        $this->flushAll();
        self::assertSame(1, $this->cartOf($line->id));
    }

    /** It was left out without a word. */
    #[Test]
    #[Group('fail-closed')]
    public function aCollectionThatGainsOneWhoseRowIsGone(): void
    {
        $entry = $this->goneEntry();
        $logbook = $this->found(LogbookFixture::class, 2);
        $logbook->entries = [$entry];
        $this->assertRefused(LogbookFixture::class, 'entries');

        $this->session->persist($entry);
        $this->flushAll();
        self::assertSame([1, 2], $this->ids('log_entries'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function whatAHolderThatComesBackHolds(): void
    {
        $logbook = $this->found(LogbookFixture::class, 1);
        $entry = $this->goneEntry();
        $logbook->entries = [$entry, $this->found(LogEntryFixture::class, 2)];
        $this->session->forceDelete($logbook);
        $this->flushOnce();
        $this->session->persist($logbook);
        $this->assertRefused(LogbookFixture::class, 'entries');

        $this->session->persist($entry);
        $this->flushAll();
        self::assertSame([[1, 2], [1, 2]], [$this->ids('logbooks'), $this->ids('log_entries')]);
    }

    /** The row took the 0 as its key. */
    #[Test]
    #[Group('fail-closed')]
    public function oneWhoseIdIsADefaultThatTheDatabaseReplaces(): void
    {
        $loan = $this->found(LoanFixture::class, 1);
        $loan->volume = new VolumeFixture('X');
        $this->assertRefused(LoanFixture::class, 'volume');

        $this->session->persist($loan->volume);
        $this->flushAll();
        self::assertSame($loan->volume->id, $this->row('loans', 1)['volume_id']);
    }

    /** Only what was persisted by name was checked, so the line went in without its cart. */
    #[Test]
    #[Group('fail-closed')]
    public function whatIsHeldByOneThatOnlyTheFlushFinds(): void
    {
        $cart = $this->cart(1);
        $cart->lines = [...$cart->lines, $line = new CartLineFixture('X')];
        $line->cart = new CartFixture('nobody');
        $this->assertRefused(CartLineFixture::class, 'cart');

        $line->cart = $cart;
        $this->flushAll();
        self::assertSame(1, $this->cartOf($line->id));
    }

    // ── Not refused ──────────────────────────────────────────────────────

    /** The loan is looked at first, and was refused before the shelf was. */
    #[Test]
    public function oneThatTheCascadeOfAnotherReaches(): void
    {
        $loan = $this->found(LoanFixture::class, 1);
        $shelf = $this->found(ShelfFixture::class, 1);
        $loan->volume = new VolumeFixture('X');
        $shelf->volumes = [...$shelf->volumes, $loan->volume];
        $this->flushOnce();

        self::assertSame([$loan->volume->id, 1], [$this->row('loans', 1)['volume_id'], $this->row('volumes', $loan->volume->id)['shelf_id']]);
    }

    /** An object that the application made, to stand for a row that it knows. */
    #[Test]
    public function oneWithTheIdOfARow(): void
    {
        $volume = new VolumeFixture('not read');
        $volume->id = 20;
        $this->found(LoanFixture::class, 1)->volume = $volume;
        $this->flushOnce();

        self::assertSame([20, 'B'], [$this->row('loans', 1)['volume_id'], $this->row('volumes', 20)['title']]);
    }

    /** Its row is there until the end of the flush, so the key is written, and what becomes of it is for the database to say. */
    #[Test]
    public function oneThatTheSameFlushDeletes(): void
    {
        $volume = $this->found(VolumeFixture::class, 10);
        $this->found(LoanFixture::class, 1)->volume = $volume;
        $this->session->remove($volume);

        try {
            $this->session->flush();
            self::fail('The foreign key of the loan is enforced.');
        } catch (QueryException) {
            self::assertSame([[10, 20, 30], null], [$this->ids('volumes'), $this->row('loans', 1)['volume_id']]);
        }
    }

    /** Entry 1, whose row a flush deleted. */
    private function goneEntry(): LogEntryFixture
    {
        $entry = $this->found(LogEntryFixture::class, 1);
        $this->session->forceDelete($entry);
        $this->flushOnce();

        return $entry;
    }

    /**
     * The flush names the relation, and writes nothing of it and of a change that has nothing to do with it.
     *
     * @param class-string $class
     */
    private function assertRefused(string $class, string $property): void
    {
        $this->found(ExhibitFixture::class, 2)->title = 'dusk';
        $this->queries->reset();
        try {
            $this->session->flush();
            self::fail('The flush went on without an entity that a relation holds.');
        } catch (NewEntityNotPersistedException $refused) {
            self::assertSame([5347, $class, $property], [$refused->getCode(), $refused->class, $refused->property]);
        }
        self::assertSame([], $this->writes());
    }

    /** Once that is put right, the next flush writes the other change too. */
    private function flushAll(): void
    {
        $this->flushOnce();
        self::assertSame('dusk', $this->row('photos', 2)['title']);
    }
}

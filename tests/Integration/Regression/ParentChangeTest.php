<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\PhotoFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\RemarkFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── ParentChangeTest ─────────────────────────────────────────────────

/**
 * A child that changes parents while collections in memory still hold it
 * where it was: the side that changed gives the key, at that flush and after.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(RelationLoader::class)]
#[CoversClass(UnitOfWork::class)]
final class ParentChangeTest extends ForeignKeyTestCase
{
    // ── What still holds the child ───────────────────────────────────────

    #[Test]
    #[TestWith(['key', 2])]
    #[TestWith(['key', null])]
    #[TestWith(['reference', 2])]
    #[TestWith(['reference', null])]
    #[TestWith(['collection', 2])]
    public function theCollectionItLeftDoesNotTakeTheChildBack(string $side, ?int $to): void
    {
        $line = $this->lineHeldByItsCart();
        $this->move($line, $side, $to);
        $this->flushOnce();
        self::assertSame([$to, $to], [$this->cartOf(10), $line->cartId]);

        $line->sku = 'A-2';
        $this->flushOnce();
        self::assertSame([$to, 'A-2'], [$this->cartOf(10), $this->row('cart_lines', 10)['sku']]);
    }

    #[Test]
    #[TestWith([1, 2])]
    #[TestWith([2, 1])]
    public function theOrderInWhichTheParentsWereReadDoesNotMatter(int $first, int $second): void
    {
        $this->cart($first);
        $this->cart($second);
        $this->move($this->lineHeldByItsCart(), 'collection', 2);
        $this->flushOnce();

        self::assertSame(2, $this->cartOf(10));
    }

    #[Test]
    public function sidesThatWereOnlyReadWriteNothing(): void
    {
        $this->lineHeldByItsCart();
        $student = $this->found(StudentFixture::class, 1);
        $this->session->loadRelations([$student], ['locker']);
        self::assertCount(1, [...$student->enrollments]);
        self::assertSame('L1', $student->locker?->label);
        $this->queries->reset();
        $this->session->flush();

        self::assertSame([], $this->writes());
    }

    // ── What gains it ────────────────────────────────────────────────────

    #[Test]
    #[TestWith(['key', 2])]
    #[TestWith(['key', null])]
    #[TestWith(['reference', 2])]
    #[TestWith(['reference', null])]
    public function aChildDetachedByHandGoesToTheParentThatGainedIt(string $detached, ?int $to): void
    {
        $line = $this->lineHeldByItsCart();
        $this->move($line, $detached, null);
        $cart = $to === null ? new CartFixture('dora') : $this->cart($to);
        $cart->lines = [$line];
        $this->session->persist($cart);
        $this->flushOnce();

        self::assertSame($cart->id, $this->cartOf(10));
    }

    /** The flush reads the volume for that: only the loan knew it, by its id. */
    #[Test]
    public function aChildThatWasNotReadYetGoesToTheParentThatGainedIt(): void
    {
        $this->connection->execute('UPDATE loans SET volume_id = 30 WHERE id = 1');
        $volume = $this->found(LoanFixture::class, 1)->volume;
        $shelf  = $this->found(ShelfFixture::class, 1);
        self::assertInstanceOf(VolumeFixture::class, $volume);
        $shelf->volumes = [...$shelf->volumes, $volume];
        self::assertTrue((new \ReflectionClass($volume))->isUninitializedLazyObject($volume));
        $this->flushOnce();

        self::assertSame([1, [10, 20, 30]], [$this->row('volumes', 30)['shelf_id'], $this->ids('volumes')]);
    }

    #[Test]
    public function aParentMayTakeAgainTheChildThatItLetGo(): void
    {
        $line = $this->lineHeldByItsCart();
        $this->move($line, 'collection', 2);
        $this->flushOnce();
        $this->move($line, 'key', 3);
        $this->flushOnce();
        $this->cart(2)->lines = [];
        $this->flushOnce();
        self::assertSame(3, $this->cartOf(10), 'two collections that it left change nothing');

        $this->move($line, 'collection', 2);
        $this->flushOnce();
        self::assertSame(2, $this->cartOf(10));
    }

    #[Test]
    public function theParentThatItLeftMayTakeTheChildAgain(): void
    {
        $line = $this->lineHeldByItsCart();
        $this->move($line, 'collection', 2);
        $this->flushOnce();
        $this->cart(1)->lines = [];
        $this->flushOnce();
        $this->move($line, 'collection', 1);
        $this->flushOnce();

        self::assertSame(1, $this->cartOf(10));
    }

    /** The key names the cart still, so its collection says nothing new, and the change by hand does. */
    #[Test]
    public function aParentThatTheKeyNamesAlreadyGainsNothing(): void
    {
        $line = $this->lineHeldByItsCart();
        $this->cart(1)->lines = [];
        $this->flushOnce();
        $this->cart(1)->lines = [$line];
        $line->cartId = 2;
        $this->flushOnce();

        self::assertSame(2, $this->cartOf(10));
    }

    #[Test]
    public function aCollectionEmptiedBeforeTheFlushTakesNothing(): void
    {
        $cart = $this->cart(2);
        $cart->lines = [$this->line(10)];
        $this->session->persist($cart);
        $cart->lines = [];
        $this->flushOnce();

        self::assertSame(1, $this->cartOf(10));
    }

    /** The cart that held it as it was persisted gave it the key, whatever became of the line before the flush. */
    #[Test]
    public function norDoesItTakeANewChildThatItHeldAsThatWasPersisted(): void
    {
        $cart = $this->cart(2);
        $cart->lines = [$line = new CartLineFixture('X')];
        $this->session->persist($cart);
        $cart->lines = [];
        $this->flushOnce();

        self::assertNull($this->cartOf($line->id));
    }

    /** It is in the other shelf, which gets no row, and not in the first one any more. */
    #[Test]
    public function aNewChildThatWentToAParentWithoutARowDoesNotGoBack(): void
    {
        $volume = new VolumeFixture('X');
        foreach ([$this->found(ShelfFixture::class, 1), $other = new ShelfFixture('west')] as $shelf) {
            $shelf->volumes = [$volume];
            $this->session->persist($shelf);
            $shelf->volumes = $shelf === $other ? [$volume] : [];
        }
        $this->session->remove($other);
        $this->flushOnce();

        self::assertNull($this->row('volumes', $volume->id)['shelf_id']);
    }

    // ── What lets it go ──────────────────────────────────────────────────

    #[Test]
    public function theParentLeftWithTheChildTakesItWhenTheOtherLetsItGo(): void
    {
        $line = $this->lineHeldByItsCart();
        $this->move($line, 'collection', 2);
        $this->flushOnce();
        $this->cart(2)->lines = [];
        $this->flushOnce();

        self::assertSame(1, $this->cartOf(10));
    }

    #[Test]
    public function aParentThatLetsTheChildGoLeavesTheKeyOfTheOtherParentAlone(): void
    {
        $enrollments = [...$this->found(StudentFixture::class, 1)->enrollments];
        self::assertSame($enrollments, [...$this->found(CourseFixture::class, 1)->enrollments]);
        $student = $this->found(StudentFixture::class, 2);
        $student->enrollments = $enrollments;
        $this->found(CourseFixture::class, 2)->enrollments = $enrollments;
        $this->flushOnce();
        $student->enrollments = [];
        $this->flushOnce();

        self::assertSame([1, 2], [$this->row('enrollments', 1)['student_id'], $this->row('enrollments', 1)['course_id']]);
    }

    #[Test]
    #[TestWith(['key', 3])]
    #[TestWith(['key', null])]
    #[TestWith(['reference', 3])]
    #[TestWith(['reference', null])]
    #[TestWith(['collection', 3])]
    public function anyOtherSideWinsOverTheParentLeftWithTheChild(string $side, ?int $to): void
    {
        $line = $this->lineHeldByItsCart();
        $this->move($line, 'reference', 2);
        $this->move($line, 'collection', 2);
        $this->flushOnce();
        $this->cart(2)->lines = [];
        $this->move($line, $side, $to);
        $this->flushOnce();

        self::assertSame($to, $this->cartOf(10));
    }

    // ── Types, other columns and circles ─────────────────────────────────

    #[Test]
    #[TestWith(['video', 2])]
    #[TestWith(['video', 1], 'the same id')]
    public function aPolymorphicKeyChangedByHandIsKept(string $type, int $id): void
    {
        $remarks = [...$this->found(PhotoFixture::class, 1)->remarks];
        self::assertCount(1, $remarks);
        $remarks[0]->remarkableType = $type;
        $remarks[0]->remarkableId = $id;
        $this->flushOnce();

        self::assertSame([$type, $id], [$this->row('remarks', 2)['remarkable_type'], $this->row('remarks', 2)['remarkable_id']]);
    }

    #[Test]
    public function aTypeGivenWithTheNullOfAPolymorphicReferenceIsKept(): void
    {
        $remark = $this->found(RemarkFixture::class, 2);
        self::assertInstanceOf(PhotoFixture::class, $remark->remarkable);
        $remark->remarkable = null;
        $remark->remarkableType = 'video';
        $this->flushOnce();

        self::assertSame(['video', 1], [$this->row('remarks', 2)['remarkable_type'], $this->row('remarks', 2)['remarkable_id']]);
    }

    #[Test]
    public function aPolymorphicParentTakesTheChildOfAnotherTypeWithTheSameId(): void
    {
        $photo = $this->found(PhotoFixture::class, 2);
        $photo->remarks = [$this->found(RemarkFixture::class, 1)];
        $this->flushOnce();

        self::assertSame(['photo', 2], [$this->row('remarks', 1)['remarkable_type'], $this->row('remarks', 1)['remarkable_id']]);
    }

    #[Test]
    #[TestWith([null, 55], 'only read')]
    #[TestWith([2, 351], 'another country')]
    #[TestWith([0, 1], 'a new one')]
    public function aReferenceGivesTheColumnThatOwnerKeyNames(?int $country, int $code): void
    {
        $address = $this->found(AddressFixture::class, 1);
        $this->session->loadRelations([$address], ['country']);
        if ($country !== null) {
            $address->country = $country === 0 ? new CountryFixture(1, 'Canada') : $this->found(CountryFixture::class, $country);
            $this->session->persist($address->country);
        }
        $address->street = 'Rua Nova';
        $this->flushOnce();

        self::assertSame([$code, 'Rua Nova'], [$this->row('addresses', 1)['country_code'], $this->row('addresses', 1)['street']]);
    }

    #[Test]
    public function rowsThatReferToEachOtherAreUpdated(): void
    {
        [$root, $leaf, $itself] = array_map(fn(int $id): NodeFixture => $this->found(NodeFixture::class, $id), [1, 2, 3]);
        self::assertSame(['root', 'itself'], [$leaf->parent?->name, $itself->parent?->name]);
        $root->parent = $leaf;
        $leaf->name = 'branch';
        $itself->name = 'me';
        $this->flushOnce();

        self::assertSame(
            [['parent_id' => 2, 'name' => 'root'], ['parent_id' => 1, 'name' => 'branch'], ['parent_id' => 3, 'name' => 'me']],
            $this->connection->fetchAll('SELECT parent_id, name FROM nodes ORDER BY id'),
        );
    }

    #[Test]
    public function whatACollectionHoldsIsDeletedBeforeItsParent(): void
    {
        $student = $this->found(StudentFixture::class, 1);
        $this->session->loadRelations([$student], ['locker']);
        self::assertNotNull($student->locker);
        $children = [...$student->enrollments, $student->locker];
        $this->session->remove($student);
        array_map($this->session->remove(...), $children);
        $this->flushOnce();

        self::assertSame([], $this->connection->fetchAll('SELECT id FROM students WHERE id = 1 UNION ALL SELECT id FROM enrollments UNION ALL SELECT id FROM lockers'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** Line 10 as the collection of cart 1 holds it, with its reference read. */
    private function lineHeldByItsCart(): CartLineFixture
    {
        $lines = [...$this->cart(1)->lines];
        self::assertCount(1, $lines);
        self::assertSame('ana', $lines[0]->cart?->owner);

        return $lines[0];
    }

    private function move(CartLineFixture $line, string $side, ?int $to): void
    {
        $cart = $to === null ? null : $this->cart($to);
        if ($side === 'collection') {
            self::assertNotNull($cart);
            $cart->lines = [$line];
        } elseif ($side === 'reference') {
            $line->cart = $cart;
        } else {
            $line->cartId = $to;
        }
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\QueryException;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CouponFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\PhotoFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\RemarkFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── NewParentKeyTest ─────────────────────────────────────────────────

/**
 * The foreign key of a row whose parent is inserted by the same flush. Until
 * 8.3.0 the next flush wrote it, if there was one; meanwhile the row kept its
 * old parent, and a polymorphic key had the new type with the old id.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(RelationLoader::class)]
#[CoversClass(UnitOfWork::class)]
final class NewParentKeyTest extends ForeignKeyTestCase
{
    #[Test]
    public function aNewReferenceGivesItsKey(): void
    {
        $line = $this->line(10);
        $line->coupon = new CouponFixture('WELCOME');
        $this->flushOnce();

        self::assertSame($line->coupon->id, $this->row('cart_lines', 10)['coupon_id']);
        self::assertSame($line->coupon->id, $line->couponId);
        self::assertSame(1, $this->cartOf(10), 'the other key stays');
    }

    #[Test]
    #[TestWith([10], 'from another parent')]
    #[TestWith([30], 'from none')]
    public function aNewParentGivesItsKeyToWhatItsCollectionHolds(int $id): void
    {
        $cart = new CartFixture('dora');
        $cart->lines = [$this->line($id), $added = new CartLineFixture('D')];
        $this->session->persist($cart);
        $this->flushOnce();

        self::assertSame([$cart->id, $cart->id], [$this->cartOf($id), $this->cartOf($added->id)]);
        self::assertSame($cart->id, $this->line($id)->cartId);
    }

    /** The 0 that it holds until then is no id. */
    #[Test]
    #[TestWith(['reference'])]
    #[TestWith(['collection'])]
    public function aNewParentWithADefaultIdGivesTheOneThatTheDatabaseGenerates(string $side): void
    {
        $shelf = new ShelfFixture('west');
        $volume = $this->found(VolumeFixture::class, 10);
        if ($side === 'reference') {
            $volume->shelf = $shelf;
        } else {
            $shelf->volumes = [$volume];
            $this->session->persist($shelf);
        }
        $this->flushOnce();

        self::assertSame([3, 3, 3], [$shelf->id, $volume->shelfId, $this->row('volumes', 10)['shelf_id']]);
    }

    #[Test]
    public function aNewParentGivesItsKeyToWhatItsHasOneHolds(): void
    {
        $student = new StudentFixture('caio');
        $student->locker = $this->found(LockerFixture::class, 1);
        $this->session->persist($student);
        $this->flushOnce();

        self::assertSame($student->id, $this->row('lockers', 1)['student_id']);
    }

    #[Test]
    public function aNewParentThatTakesItsIdInACallbackGivesItsKey(): void
    {
        $student = $this->found(StudentFixture::class, 1);
        $student->sponsor = new SponsorFixture('acme');
        $this->flushOnce();

        self::assertSame(['sponsor-acme', 'sponsor-acme'], [$this->row('students', 1)['sponsor_id'], $student->sponsorId]);
    }

    #[Test]
    public function aChildPersistedBeforeItsNewParentIsInsertedAfterIt(): void
    {
        $line = new CartLineFixture('E');
        $cart = new CartFixture('dora');
        $this->session->persist($line);
        $cart->lines = [$line];
        $this->session->persist($cart);
        $this->flushOnce();

        self::assertSame($cart->id, $this->cartOf($line->id));
    }

    #[Test]
    #[TestWith(['reference'])]
    #[TestWith(['collection'])]
    public function aPolymorphicKeyIsWrittenWithItsType(string $side): void
    {
        $remark = $this->found(RemarkFixture::class, 1);
        $photo = new PhotoFixture('moon');
        if ($side === 'reference') {
            $remark->remarkable = $photo;
        } else {
            $photo->remarks = [$remark];
        }
        $this->session->persist($photo);
        $this->flushOnce();

        self::assertSame(['photo', $photo->id], [$this->row('remarks', 1)['remarkable_type'], $this->row('remarks', 1)['remarkable_id']]);
    }

    #[Test]
    public function aNewParentGivesTheTypeThatItsRelationDeclares(): void
    {
        $album = new AlbumFixture('trip');
        $album->remarks = [$this->found(RemarkFixture::class, 1)];
        $this->session->persist($album);
        $this->flushOnce();

        self::assertSame(['album', $album->id], [$this->row('remarks', 1)['remarkable_type'], $this->row('remarks', 1)['remarkable_id']]);
    }

    #[Test]
    public function aChainOfNewParentsIsWrittenAtOnce(): void
    {
        $leaf = $this->found(NodeFixture::class, 2);
        $leaf->parent = $middle = new NodeFixture('middle');
        $middle->parent = $top = new NodeFixture('top');
        $this->flushOnce();

        self::assertSame([$middle->id, $top->id, null], array_map(fn(int $id): mixed => $this->row('nodes', $id)['parent_id'], [2, $middle->id, $top->id]));
    }

    #[Test]
    public function aNewParentMayReferToTheRowItself(): void
    {
        $root = $this->found(NodeFixture::class, 1);
        $root->parent = $new = new NodeFixture('above');
        $new->parent = $root;
        $this->flushOnce();

        self::assertSame([$new->id, 1], [$this->row('nodes', 1)['parent_id'], $this->row('nodes', $new->id)['parent_id']]);
    }

    #[Test]
    #[TestWith([true], 'new parents, a row')]
    #[TestWith([false], 'parents with rows, a new child')]
    public function aChildOfTwoParentsTakesBothKeys(bool $newParents): void
    {
        $student = $newParents ? new StudentFixture('caio') : $this->found(StudentFixture::class, 2);
        $course = $newParents ? new CourseFixture('css') : $this->found(CourseFixture::class, 2);
        $enrollment = $newParents ? $this->found(EnrollmentFixture::class, 1) : new EnrollmentFixture('2027');
        $student->enrollments = [$enrollment];
        $course->enrollments = [$enrollment];
        $this->session->persist($student);
        $this->session->persist($course);
        $this->flushOnce();

        $row = $this->row('enrollments', $enrollment->id);
        self::assertSame([$student->id, $course->id], [$row['student_id'], $row['course_id']]);
    }

    #[Test]
    public function whatANewParentTookIsThereWhenTheOldOneIsDeletedWithItsRows(): void
    {
        $old = $this->cart(1);
        $new = new CartFixture('dora');
        $new->lines = [...$old->lines];
        $old->lines = [];
        $this->session->persist($new);
        $this->session->remove($old);
        $this->flushOnce();

        self::assertSame($new->id, $this->cartOf(10));
    }

    #[Test]
    public function theRowIsUpdatedOnceWithAllThatAnUpdateSetsOff(): void
    {
        $enrollment = $this->found(EnrollmentFixture::class, 1);
        $enrollment->course = new CourseFixture('css');
        $this->session->persist($enrollment->course);
        $this->flushOnce();

        $row = $this->row('enrollments', 1);
        self::assertSame([$enrollment->course->id, 1], [$row['course_id'], $row['version']]);
        self::assertNotNull($row['updated_at']);
        self::assertSame(['preUpdate', 'postUpdate'], $enrollment->calls);
        $audited = $this->connection->fetchAll('SELECT changes FROM enrollment_audit');
        self::assertCount(1, $audited);
        self::assertIsString($audited[0]['changes']);
        $changes = json_decode($audited[0]['changes'], associative: true);
        self::assertIsArray($changes);
        self::assertSame([1, $enrollment->course->id], $changes['course_id'] ?? null);
    }

    #[Test]
    public function aNewParentThatIsRefusedTakesNothing(): void
    {
        $refused = new CartFixture('refused');
        $refused->lines = [$this->line(10)];
        $this->session->persist($refused);
        try {
            $this->session->flush();
            self::fail('the database refuses the cart');
        } catch (QueryException) {
            self::assertSame(1, $this->cartOf(10));
        }

        $cart = new CartFixture('dora');
        $cart->lines = [$this->line(10)];
        $this->session->persist($cart);
        $this->flushOnce();
        self::assertSame($cart->id, $this->cartOf(10), 'read again, it goes to another');
    }

    #[Test]
    public function aCallbackBeforeTheUpdateMayChangeTheReference(): void
    {
        $enrollment = $this->found(EnrollmentFixture::class, 1);
        $enrollment->nextCourse = $this->found(CourseFixture::class, 2);
        $enrollment->term = '2027';
        $this->flushOnce();

        $row = $this->row('enrollments', 1);
        self::assertSame([2, '2027', 1], [$row['course_id'], $row['term'], $row['version']]);
    }
}

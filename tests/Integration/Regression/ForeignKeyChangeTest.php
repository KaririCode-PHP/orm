<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Core\Relation\RelationLoader;
use KaririCode\ORM\Core\UnitOfWork\ForeignKeySync;
use KaririCode\ORM\Core\UnitOfWork\RelationCascade;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\IssueFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

// ── ForeignKeyChangeTest ─────────────────────────────────────────────

/**
 * A foreign key and the reference beside it: the side that changed is the
 * one written. Until 8.3.0 a reference that had only been read put its old
 * id back, in silence, over a key that the application had changed.
 */
#[CoversClass(ForeignKeySync::class)]
#[CoversClass(RelationCascade::class)]
#[CoversClass(RelationLoader::class)]
#[CoversClass(UnitOfWork::class)]
final class ForeignKeyChangeTest extends ForeignKeyTestCase
{
    #[Test]
    public function aChangedKeyStaysChangedBesideAReferenceThatWasOnlyRead(): void
    {
        $line = $this->line(10);
        self::assertSame('ana', $line->cart?->owner);

        $line->cartId = 2;
        $this->session->flush();
        self::assertSame(2, $this->cartOf(10));

        $line->sku = 'A-2';
        $this->session->flush();
        self::assertSame(2, $this->cartOf(10), 'nor does a later flush put the old key back');
        self::assertSame(2, $line->cartId);
    }

    #[Test]
    public function theKeysOfTwoReferencesStayChangedEach(): void
    {
        $line = $this->line(40);
        self::assertSame(['caio', 'TEN'], [$line->cart?->owner, $line->coupon?->code]);

        $line->cartId = 2;
        $line->couponId = null;
        $this->flushOnce();

        self::assertSame([2, null], [$this->cartOf(40), $this->row('cart_lines', 40)['coupon_id']]);
    }

    #[Test]
    public function aKeyOfAReferenceLoadedOnRequestStaysChangedToo(): void
    {
        $line = $this->line(10);
        $this->session->loadRelations([$line], ['cart']);

        $line->cartId = 2;
        $this->session->flush();

        self::assertSame(2, $this->cartOf(10));
    }

    #[Test]
    public function aKeyOfAReferenceReadWithItsEntityStaysChangedToo(): void
    {
        $issue = $this->found(IssueFixture::class, 1);
        self::assertSame('Cariri', $issue->magazine?->title);

        $issue->magazineId = 2;
        $this->flushOnce();

        self::assertSame(2, $this->row('issues', 1)['magazine_id']);
    }

    #[Test]
    public function aReferenceSetToNullClearsTheKey(): void
    {
        $line = $this->line(10);
        $line->cart = null;
        $this->session->flush();

        self::assertNull($this->cartOf(10));
        self::assertNull($line->cartId);

        $written = new CartLineFixture('C');
        $written->cart = $this->cart(3);
        $this->session->persist($written);
        $this->session->flush();
        self::assertSame(3, $this->cartOf($written->id));

        $written->cart = null;
        $this->session->flush();
        self::assertNull($this->cartOf($written->id), 'the same for a reference this session wrote');
    }

    #[Test]
    public function aKeyGivenWithTheNullIsKept(): void
    {
        $line = $this->line(10);
        $line->cart = null;
        $line->cartId = 3;
        $this->session->flush();

        self::assertSame(3, $this->cartOf(10));
    }

    #[Test]
    public function aChangedKeyIsKeptWhenACallbackClearsTheReference(): void
    {
        $enrollment = $this->found(EnrollmentFixture::class, 1);
        self::assertSame('php', $enrollment->course?->name);

        $enrollment->courseId     = 2;
        $enrollment->leavesCourse = true;
        $this->flushOnce();

        self::assertNull($enrollment->course);
        self::assertSame(2, $this->row('enrollments', 1)['course_id']);
    }

    #[Test]
    public function aKeyWithoutItsReferenceIsNoNull(): void
    {
        $line = new CartLineFixture('D');
        $line->cartId = 2;
        $this->session->persist($line);
        $this->session->flush();
        $line->sku = 'D-2';
        $this->session->flush();

        self::assertSame(2, $this->cartOf($line->id));
    }

    #[Test]
    public function aReferenceNotReadYetGivesItsKeyWithoutBeingRead(): void
    {
        $line = $this->line(10);
        $other = $this->line(20);
        $line->cart = $other->cart;
        $new = new CartLineFixture('E');
        $new->cart = $other->cart;
        $this->session->persist($new);
        $this->session->flush();

        self::assertSame([2, 2], [$this->cartOf(10), $this->cartOf($new->id)]);
        self::assertInstanceOf(CartFixture::class, $other->cart);
        self::assertTrue((new \ReflectionClass(CartFixture::class))->isUninitializedLazyObject($other->cart));
    }

    #[Test]
    public function aReadonlyKeyIsNotWrittenAgain(): void
    {
        $parcel = $this->session->getRepository(ParcelFixture::class)->find(10);
        self::assertInstanceOf(ParcelFixture::class, $parcel);
        self::assertSame('Crato', $parcel->depot?->city);
        self::assertCount(1, [...$parcel->depot->parcels], 'the other side is loaded as well');

        $this->session->flush();
        $parcel->label = 'maps';
        $this->session->flush();

        self::assertSame(['depot_id' => 1, 'label' => 'maps'], $this->connection->fetchOne('SELECT depot_id, label FROM parcels WHERE id = 10'));
    }

    #[Test]
    public function aReadonlyKeyGivenWithItsReferenceIsNotWrittenAgain(): void
    {
        $parcel = new ParcelFixture(depotId: 1, label: 'pens');
        $parcel->depot = $this->found(DepotFixture::class, 1);
        $this->session->persist($parcel);
        $this->flushOnce();

        self::assertSame(1, $this->row('parcels', $parcel->id)['depot_id']);
    }
}

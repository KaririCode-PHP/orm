<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\UnitOfWork\IdHistory;
use KaririCode\ORM\Core\UnitOfWork\UnitOfWork;
use KaririCode\ORM\Exception\TenantBoundaryException;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CartLineFixture;
use KaririCode\ORM\Tests\Integration\Core\Relation\Fixture\CouponFixture;
use KaririCode\ORM\Tests\Support\SessionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

// ── ReferenceOfAnotherSessionTest ────────────────────────────────────

/**
 * A reference that was not read yet, and that this session did not make: the
 * session does not know its id, so the row is read, or the reference refused.
 * What was asked with it was lost in silence.
 */
#[CoversClass(IdHistory::class)]
#[CoversClass(UnitOfWork::class)]
final class ReferenceOfAnotherSessionTest extends ForeignKeyTestCase
{
    /** Its relation to the coupon cascades persist, and that to the cart does not. */
    #[Test]
    #[TestWith([20], 'a line with a row')]
    #[TestWith([null], 'a new line')]
    public function itGivesItsKeyAndGetsNoSecondRow(?int $id): void
    {
        $other        = $this->lineOfAnotherSession();
        $line         = $id === null ? new CartLineFixture('E') : $this->line($id);
        $line->cart   = self::notRead($other->cart);
        $line->coupon = self::notRead($other->coupon);
        $this->session->persist($line);
        $this->flushOnce();
        $line->sku = 'E-2';
        $this->flushOnce();

        $row = $this->row('cart_lines', $line->id);
        self::assertSame([3, 1, 'E-2'], [$row['cart_id'], $row['coupon_id'], $row['sku']]);
        self::assertSame([[1, 2, 3], [1]], [$this->ids('carts'), $this->ids('coupons')]);
    }

    #[Test]
    #[TestWith(['remove'])]
    #[TestWith(['forceDelete'])]
    public function itsRowIsDeleted(string $how): void
    {
        $this->session->remove($this->line(40));
        $this->cancel(self::notRead($this->lineOfAnotherSession()->coupon), $how);
        $this->flushOnce();

        self::assertSame([[10, 20, 30], []], [$this->ids('cart_lines'), $this->ids('coupons')]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[TestWith(['assign'])]
    #[TestWith(['remove'])]
    #[TestWith(['forceDelete'])]
    public function oneOfARequestThatHasEndedIsRefused(string $how): void
    {
        $coupon = self::notRead($this->line(40)->coupon);
        $this->session->resetForRequest();

        $this->expectException(TenantBoundaryException::class);
        if ($how === 'assign') {
            $this->line(20)->coupon = $coupon;
        } else {
            $this->cancel($coupon, $how);
        }
        $this->session->flush();
    }

    /** The line 40, with the cart 3 and the coupon 1. */
    private function lineOfAnotherSession(): CartLineFixture
    {
        $line = SessionFactory::create($this->connection)->getRepository(CartLineFixture::class)->find(40);
        self::assertInstanceOf(CartLineFixture::class, $line);

        return $line;
    }

    /**
     * @template T of Entity
     * @param T|null $reference
     * @return T
     */
    private static function notRead(?Entity $reference): Entity
    {
        self::assertNotNull($reference);
        self::assertTrue((new \ReflectionClass($reference))->isUninitializedLazyObject($reference));

        return $reference;
    }

    private function cancel(CouponFixture $coupon, string $how): void
    {
        $how === 'remove' ? $this->session->remove($coupon) : $this->session->forceDelete($coupon);
    }
}

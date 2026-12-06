<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Lazy belongs_to into the payments hierarchy: to the root, to a class with a subclass, to a leaf. */
#[ORM\Entity(table: 'refunds')]
final class RefundFixture implements Entity
{
    /** The root has subclasses: no ghost can stand for its row, so it loads with the refund. */
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: PaymentFixture::class, foreignKey: 'payment_id')]
    public ?PaymentFixture $payment = null;

    /** A class with a value and a subclass: loaded with the refund as well. */
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: PixPaymentFixture::class, foreignKey: 'pix_id')]
    public ?PixPaymentFixture $pix = null;

    /** A leaf: a ghost until it is read. */
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: CardPaymentFixture::class, foreignKey: 'card_id')]
    public ?CardPaymentFixture $card = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column(name: 'payment_id')]
        public ?int $paymentId = null,
        #[ORM\Column(name: 'card_id')]
        public ?int $cardId = null,
        #[ORM\Column(name: 'pix_id')]
        public ?int $pixId = null,
    ) {}
}

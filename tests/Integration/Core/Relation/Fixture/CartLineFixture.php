<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Its cart does not cascade; its coupon is persisted with it. */
#[ORM\Entity(table: 'cart_lines')]
final class CartLineFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: CartFixture::class, foreignKey: 'cart_id')]
    public ?CartFixture $cart = null;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: CouponFixture::class, foreignKey: 'coupon_id', cascade: ['persist'])]
    public ?CouponFixture $coupon = null;

    #[ORM\Column(name: 'cart_id')]
    public ?int $cartId = null;

    #[ORM\Column(name: 'coupon_id')]
    public ?int $couponId = null;

    public function __construct(
        #[ORM\Column]
        public string $sku,
    ) {}
}

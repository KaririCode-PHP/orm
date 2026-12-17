<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Persisting or removing a cart carries over to its lines. */
#[ORM\Entity(table: 'carts')]
final class CartFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    /** @var iterable<CartLineFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: CartLineFixture::class, foreignKey: 'cart_id', cascade: ['persist', 'remove'])]
    public iterable $lines = [];

    public function __construct(
        #[ORM\Column]
        public string $owner,
    ) {}
}

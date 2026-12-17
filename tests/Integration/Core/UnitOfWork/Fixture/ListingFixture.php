<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** One required and one nullable embedded price, beside a plain column. */
#[ORM\Entity(table: 'listings')]
final class ListingFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $title,
        #[ORM\Embedded(class: PriceFixture::class, prefix: 'price_')]
        public PriceFixture $price,
        #[ORM\Embedded(class: PriceFixture::class, prefix: 'sale_', nullable: true)]
        public ?PriceFixture $sale = null,
    ) {}
}

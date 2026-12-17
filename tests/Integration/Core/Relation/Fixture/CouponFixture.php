<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'coupons')]
final class CouponFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    public function __construct(
        #[ORM\Column]
        public string $code,
    ) {}
}

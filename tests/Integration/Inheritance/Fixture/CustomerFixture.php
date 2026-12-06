<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Relations whose targets are subclasses of the payments hierarchy. */
#[ORM\Entity(table: 'customers')]
final class CustomerFixture implements Entity
{
    /** @var list<PixPaymentFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: PixPaymentFixture::class, foreignKey: 'customer_id')]
    public array $pixPayments = [];

    /** @var list<CardPaymentFixture> */
    #[ORM\Relation(type: ORM\Relation::MANY_TO_MANY, targetEntity: CardPaymentFixture::class, pivotTable: 'favorites', pivotForeignKey: 'customer_id', pivotRelatedKey: 'payment_id')]
    public array $favoriteCards = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}

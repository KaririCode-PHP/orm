<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Its key is the code of the country, as ownerKey says. */
#[ORM\Entity(table: 'addresses')]
final class AddressFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: CountryFixture::class, foreignKey: 'country_code', ownerKey: 'code')]
    public ?CountryFixture $country = null;

    #[ORM\Column(name: 'country_code')]
    public ?int $countryCode = null;

    public function __construct(
        #[ORM\Column]
        public string $street,
    ) {}
}

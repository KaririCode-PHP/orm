<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Schema\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Every column kind the schema tooling sees: identity id, data, embedded, soft delete, version, two indexes. */
#[ORM\Entity(table: 'warehouses')]
#[ORM\SoftDeletable(column: 'deleted_at')]
#[ORM\Index(columns: ['city'])]
#[ORM\Index(columns: ['code', 'city'], unique: true, name: 'warehouses_code_city')]
final class WarehouseFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Version]
    public int $version = 0;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Embedded(class: AddressFixture::class, prefix: 'address_', nullable: true)]
    public ?AddressFixture $address = null;

    public function __construct(
        #[ORM\Column]
        public string $code,
        #[ORM\Column]
        public string $city,
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A root whose intermediate class keeps a mapped property private. */
#[ORM\Entity(table: 'vaults')]
#[ORM\Discriminator(column: 'kind', map: ['deep' => DeepVaultFixture::class])]
abstract class VaultFixture implements Entity
{
    #[ORM\Id]
    public readonly int $id;
}

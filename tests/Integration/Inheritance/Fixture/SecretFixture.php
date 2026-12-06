<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** A root whose mapped property is private: its subclass cannot see it. */
#[ORM\Entity(table: 'secrets')]
#[ORM\Discriminator(column: 'kind', map: ['plain' => PlainSecretFixture::class])]
abstract class SecretFixture implements Entity
{
    #[ORM\Id]
    public readonly int $id;

    #[ORM\Column]
    private string $code = '';

    public function code(): string
    {
        return $this->code;
    }
}

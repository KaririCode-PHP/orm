<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;

/** Between the root and DeepVaultFixture, with a private mapped property DeepVaultFixture cannot see. */
abstract class SealedVaultFixture extends VaultFixture
{
    #[ORM\Column]
    private string $pin = '';

    public function pin(): string
    {
        return $this->pin;
    }
}

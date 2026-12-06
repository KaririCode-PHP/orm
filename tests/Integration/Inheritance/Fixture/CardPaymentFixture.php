<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;

/** kind 'card', with nullable columns of its own (one private, which it sees) and an audit table apart. */
#[ORM\Auditable(table: 'card_audit')]
final class CardPaymentFixture extends PaymentFixture
{
    #[ORM\Column(name: 'card_last4')]
    public ?string $last4 = null;

    #[ORM\Column(name: 'card_brand')]
    private ?string $brand = null;

    public function brand(): ?string
    {
        return $this->brand;
    }

    public function rebrand(string $brand): void
    {
        $this->brand = $brand;
    }
}

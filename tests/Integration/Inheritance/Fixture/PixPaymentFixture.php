<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Inheritance\Fixture;

use KaririCode\ORM\Attribute as ORM;

/** kind 'pix'; a query for it also selects its subclass's rows. Its index lives in the root's table. */
#[ORM\Index(columns: ['pix_key'])]
class PixPaymentFixture extends PaymentFixture
{
    #[ORM\Column(name: 'pix_key')]
    public ?string $pixKey = null;
}

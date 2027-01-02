<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Has an object as id, and an alias that others refer to it by. */
#[ORM\Entity(table: 'accounts')]
final class AccountFixture implements Entity
{
    #[ORM\Id, ORM\Column(type: 'account_number')]
    public AccountNumber $number;

    #[ORM\Column]
    public ?string $alias = null;
}

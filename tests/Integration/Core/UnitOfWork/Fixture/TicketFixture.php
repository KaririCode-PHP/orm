<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Nothing of it is mapped but the id that the database generates. */
#[ORM\Entity(table: 'tickets')]
final class TicketFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;
}

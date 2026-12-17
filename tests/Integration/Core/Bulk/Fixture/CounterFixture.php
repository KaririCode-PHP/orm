<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Bulk\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Nothing to insert: the database generates the only column. */
#[ORM\Entity(table: 'counters')]
final class CounterFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;
}

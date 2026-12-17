<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** A sequence id with the default name, in a schema other than public. */
#[Entity(table: 'ledgers', schema: 'billing')]
final class LedgerFixture implements EntityContract
{
    #[Id(strategy: 'sequence')]
    public readonly int $id;

    #[Column]
    public string $name = '';
}

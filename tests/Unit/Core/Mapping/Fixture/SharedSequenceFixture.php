<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** A sequence id from a qualified sequence of another schema, five ids per value. */
#[Entity(table: 'entries', schema: 'billing')]
final class SharedSequenceFixture implements EntityContract
{
    #[Id(strategy: 'sequence', sequenceName: 'shared.ids', allocationSize: 5)]
    public readonly int $id;
}

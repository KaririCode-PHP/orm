<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\Entity as EntityContract;

/** A fetch mode #[Relation] does not know. */
#[Entity(table: 'bad_relation')]
final class BadRelationFixture implements EntityContract
{
    #[Id]
    public readonly int $id;

    #[Relation(type: Relation::BELONGS_TO, targetEntity: LedgerFixture::class, foreignKey: 'ledger_id', fetch: 'sometimes')]
    public ?LedgerFixture $ledger = null;
}

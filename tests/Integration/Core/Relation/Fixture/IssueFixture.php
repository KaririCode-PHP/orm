<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Relation\RelationLoadMode;

/** Its magazine loads with it (fetch: eager), so loading issues loads their magazines. */
#[ORM\Entity(table: 'issues')]
final class IssueFixture implements Entity
{
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: MagazineFixture::class, foreignKey: 'magazine_id', fetch: 'eager')]
    public ?MagazineFixture $magazine = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column(name: 'magazine_id')]
        public int $magazineId,
        #[ORM\Column]
        public int $number,
    ) {}
}

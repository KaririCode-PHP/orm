<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Relation\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Its publisher is a lazy ghost, its issues a lazy collection (fetch defaults to lazy). */
#[ORM\Entity(table: 'magazines')]
final class MagazineFixture implements Entity
{
    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: PublisherFixture::class, foreignKey: 'publisher_id')]
    public ?PublisherFixture $publisher = null;

    /** @var iterable<IssueFixture> */
    #[ORM\Relation(type: ORM\Relation::HAS_MANY, targetEntity: IssueFixture::class, foreignKey: 'magazine_id')]
    public iterable $issues = [];

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column(name: 'publisher_id')]
        public ?int $publisherId,
        #[ORM\Column]
        public string $title,
    ) {}
}

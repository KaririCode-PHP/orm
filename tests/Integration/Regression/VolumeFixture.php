<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Versioned, and its id is 0 until the database generates one. Persisting a volume carries over to its shelf. */
#[ORM\Entity(table: 'volumes')]
final class VolumeFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public int $id = 0;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: ShelfFixture::class, foreignKey: 'shelf_id', cascade: ['persist'])]
    public ?ShelfFixture $shelf = null;

    #[ORM\Column(name: 'shelf_id')]
    public ?int $shelfId = null;

    #[ORM\Column(name: 'reader_id')]
    public ?int $readerId = null;

    #[ORM\Version]
    public int $version = 0;

    public function __construct(
        #[ORM\Column]
        public string $title,
    ) {}
}

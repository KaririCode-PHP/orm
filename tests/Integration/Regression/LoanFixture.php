<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Of a volume, which persisting the loan does not carry over to. */
#[ORM\Entity(table: 'loans')]
final class LoanFixture implements Entity
{
    #[ORM\Id(strategy: 'identity')]
    public readonly int $id;

    #[ORM\Relation(type: ORM\Relation::BELONGS_TO, targetEntity: VolumeFixture::class, foreignKey: 'volume_id')]
    public ?VolumeFixture $volume = null;

    #[ORM\Column(name: 'volume_id')]
    public ?int $volumeId = null;

    public function __construct(
        #[ORM\Column]
        public string $due,
    ) {}
}

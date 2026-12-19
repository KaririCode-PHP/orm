<?php

declare(strict_types=1);

namespace OrmBench;

use Doctrine\ORM\Mapping as Doctrine;
use KaririCode\ORM\Attribute as Mapper;
use KaririCode\ORM\Contract\Entity;

#[Doctrine\Entity, Doctrine\Table(name: 'records')]
#[Mapper\Entity('records'), Mapper\MapPromoted(throughConstructor: true)]
final readonly class Record implements Entity
{
    public function __construct(
        #[Doctrine\Id, Doctrine\Column(type: 'integer'), Mapper\Id]
        public int $id,
        #[Doctrine\Column(type: 'string')]
        public string $title,
        #[Doctrine\Column(type: 'integer')]
        public int $quantity,
    ) {}
}

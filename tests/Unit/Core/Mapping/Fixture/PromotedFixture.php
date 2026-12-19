<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity('reports'), ORM\MapPromoted(throughConstructor: true)]
final readonly class PromotedFixture implements Entity
{
    /** @param array<string, int> $details */
    public function __construct(
        #[ORM\Id]
        public int $id,
        public string $displayName,
        public array $details,
        public ?\DateTimeImmutable $recordedAt,
        #[ORM\Column(name: 'reference', type: 'uuid_strict')]
        public string $externalId,
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Read through its constructor and never changed; several are inserted by one statement. */
#[ORM\Entity(table: 'labels'), ORM\MapPromoted(throughConstructor: true)]
final readonly class LabelFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public string $id,
        public string $name,
    ) {}
}

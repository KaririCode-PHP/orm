<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\EndToEnd\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'page_entries')]
final class PageEntry implements Entity
{
    public function __construct(
        #[ORM\Id, ORM\Column(name: 'entry_key')]
        public readonly int $key,
        #[ORM\Column]
        public string $label,
    ) {}

    #[ORM\PostLoad]
    public function normalize(): void
    {
        if ($this->label === 'reject') {
            throw new \RuntimeException('Rejected on load');
        }
        $this->label = strtoupper($this->label);
    }
}

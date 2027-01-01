<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'log_entries')]
#[ORM\SoftDeletable(column: 'deleted_at')]
final class LogEntryFixture implements Entity
{
    #[ORM\Version]
    public int $version = 0;

    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column(name: 'logbook_id')]
        public int $logbookId,
        #[ORM\Column]
        public string $body,
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\UnitOfWork\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Audited, without version or soft delete: an UPDATE writes one audit row. */
#[ORM\Entity(table: 'notes')]
#[ORM\Auditable(table: 'note_audit')]
final class NoteFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly int $id,
        #[ORM\Column]
        public string $body,
    ) {}
}

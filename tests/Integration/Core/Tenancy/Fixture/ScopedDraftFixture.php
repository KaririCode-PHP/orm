<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Tenant-scoped, with a trash of its own for each tenant. */
#[ORM\Entity(table: 'wt_drafts', rlsEnabled: true)]
#[ORM\SoftDeletable]
final class ScopedDraftFixture implements Entity
{
    #[ORM\Column(name: 'deleted_at', nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\Id]
        public readonly string $id,
        #[ORM\Column]
        public readonly string $tenantId,
    ) {}
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

/** Tenant-scoped: the WHERE-based strategy adds tenant_id to every read. */
#[ORM\Entity(table: 'wt_notes', rlsEnabled: true)]
final class ScopedNoteFixture implements Entity
{
    public function __construct(
        #[ORM\Id]
        public readonly string $id,
        #[ORM\Column(name: 'tenant_id')]
        public readonly string $tenantId,
        #[ORM\Column]
        public string $body,
    ) {}
}

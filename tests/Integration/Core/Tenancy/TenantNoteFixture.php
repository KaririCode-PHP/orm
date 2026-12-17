<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'tenant_notes', rlsEnabled: true)]
final class TenantNoteFixture implements Entity
{
    #[ORM\Id]
    public readonly string $id;

    #[ORM\Column(name: 'tenant_id')]
    public readonly string $tenantId;

    public function __construct(string $id, string $tenantId, #[ORM\Column] public string $body)
    {
        $this->id       = $id;
        $this->tenantId = $tenantId;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Attribute\PrePersist;
use KaririCode\ORM\Attribute\Relation;
use KaririCode\ORM\Contract\Entity as EntityContract;

#[Entity(table: 'notifications', schema: 'notify', rlsEnabled: true)]
final class NotificationFixture implements EntityContract
{
    #[Id]
    #[Column(name: 'id', type: 'uuid')]
    public readonly string $id;

    #[Column(name: 'tenant_id', type: 'uuid')]
    public readonly string $tenantId;

    #[Column(name: 'status', type: 'string')]
    public readonly string $status;

    #[Column(name: 'created_at', type: 'datetime_immutable', insertable: true, updatable: false)]
    public readonly \DateTimeImmutable $createdAt;

    /** @var list<AttachmentFixture> */
    #[Relation(type: Relation::HAS_MANY, targetEntity: AttachmentFixture::class, fetch: 'lazy')]
    public readonly array $attachments;

    #[PrePersist]
    public function onPrePersist(): void {}
}

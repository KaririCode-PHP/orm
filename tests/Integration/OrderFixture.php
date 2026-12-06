<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

#[Entity(table: 'orders')]
final class OrderFixture implements EntityContract
{
    #[Id]
    #[Column(name: 'id', type: 'uuid')]
    public readonly string $id;

    #[Column(name: 'total', type: 'decimal')]
    public readonly string $total;

    #[Column(name: 'status', type: 'string')]
    public readonly string $status;

    #[Column(name: 'placed_at', type: 'datetime_immutable')]
    public readonly \DateTimeImmutable $placedAt;

    /** @var array<string, mixed> */
    #[Column(name: 'metadata', type: 'json')]
    public readonly array $metadata;
}

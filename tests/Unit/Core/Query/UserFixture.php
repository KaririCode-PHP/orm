<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Query;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

#[Entity(table: 'users')]
final class UserFixture implements EntityContract
{
    #[Id]
    #[Column(name: 'id', type: 'uuid')]
    public readonly string $id;

    #[Column(name: 'email', type: 'string')]
    public readonly string $email;

    #[Column(name: 'status', type: 'string')]
    public readonly string $status;

    #[Column(name: 'created_at', type: 'datetime_immutable')]
    public readonly \DateTimeImmutable $createdAt;
}

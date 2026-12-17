<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping;

use KaririCode\ORM\Attribute\Column;
use KaririCode\ORM\Attribute\Entity;
use KaririCode\ORM\Attribute\Id;
use KaririCode\ORM\Contract\Entity as EntityContract;

#[Entity(table: 'attachments')]
final class AttachmentFixture implements EntityContract
{
    #[Id(strategy: 'identity')]
    public readonly int $id;

    #[Column(name: 'filename', type: 'string')]
    public readonly string $filename;
}

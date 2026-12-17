<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Relation;

use KaririCode\ORM\Contract\Entity;

final class ChildEntity implements Entity
{
    public string $id       = '';
    public string $parentId = '';
    public string $label    = '';
}

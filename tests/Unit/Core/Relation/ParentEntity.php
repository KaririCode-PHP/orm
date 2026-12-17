<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Relation;

use KaririCode\ORM\Contract\Entity;

final class ParentEntity implements Entity
{
    public string $id       = '';
    /** @var list<ChildEntity> */
    public array  $children = [];
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Tenancy\Fixture;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Specification\AbstractSpecification;

/** Starts with OR, which would select the rows that the conditions before it leave out. */
final class WideningSpecification extends AbstractSpecification
{
    #[\Override]
    public function toSqlFragment(): SqlFragment
    {
        return SqlFragment::of('OR 1 = 1');
    }

    #[\Override]
    public function isSatisfiedBy(Entity $entity): bool
    {
        return true;
    }
}

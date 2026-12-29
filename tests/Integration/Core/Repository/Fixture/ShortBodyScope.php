<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Contract\QueryScope;
use KaririCode\ORM\Core\Query\SqlFragment;

/** Hides the memos with a long body, for every entity that has one. */
final class ShortBodyScope implements QueryScope
{
    public function appliesTo(string $entityClass): bool
    {
        return property_exists($entityClass, 'body');
    }

    public function apply(string $entityClass): SqlFragment
    {
        return SqlFragment::of('length(body) <= 5');
    }
}

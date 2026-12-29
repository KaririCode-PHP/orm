<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Contract\QueryScope;
use KaririCode\ORM\Core\Query\SqlFragment;

/** Hides the memos without a star, while a number of stars is set. */
final class StarredScope implements QueryScope
{
    public function __construct(public ?int $least = 1) {}

    public function appliesTo(string $entityClass): bool
    {
        return $entityClass === MemoFixture::class;
    }

    public function apply(string $entityClass): ?SqlFragment
    {
        return $this->least === null ? null : SqlFragment::of('star_count >= :scope_least', ['scope_least' => $this->least]);
    }
}

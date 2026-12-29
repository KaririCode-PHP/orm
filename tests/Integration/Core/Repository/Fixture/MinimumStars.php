<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Specification\AbstractSpecification;

/** Memos with a number of stars, or every memo when no number is asked for. */
final class MinimumStars extends AbstractSpecification
{
    public function __construct(private readonly ?int $least = null) {}

    public function isSatisfiedBy(Entity $entity): bool
    {
        return $entity instanceof MemoFixture && ($this->least === null || $entity->starCount >= $this->least);
    }

    public function toSqlFragment(): SqlFragment
    {
        return $this->least === null ? SqlFragment::empty() : SqlFragment::of('star_count >= :least', ['least' => $this->least]);
    }
}

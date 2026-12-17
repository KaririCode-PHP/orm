<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\EndToEnd\Fixture;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Query\SqlFragment;
use KaririCode\ORM\Core\Specification\AbstractSpecification;

final class StatusIs extends AbstractSpecification
{
    public function __construct(private readonly string $status) {}

    public function isSatisfiedBy(Entity $entity): bool
    {
        return $entity instanceof ArticleFixture && $entity->status === $this->status;
    }

    public function toSqlFragment(): SqlFragment
    {
        $param = 'status_' . md5($this->status);

        return SqlFragment::of("status = :{$param}", [$param => $this->status]);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

/** Its label takes no NULL. */
final readonly class MemoTrashLabel
{
    public function __construct(public int $id, public string $deletedAt = 'kept') {}
}

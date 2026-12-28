<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

/** Its date may be NULL, which is not the default. */
final readonly class MemoTrashDate
{
    public function __construct(public int $id, public ?string $deletedAt = 'unknown') {}
}

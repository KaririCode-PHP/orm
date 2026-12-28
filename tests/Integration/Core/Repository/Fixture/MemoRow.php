<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Repository\Fixture;

/** Filled property by property: it has no constructor. No column has the name of its last three properties. */
final class MemoRow
{
    public int $id = 0;
    public string $body = '';
    public int $starCount = -1;
    public ?\DateTimeImmutable $deletedAt = null;
    public string $colour = 'yellow';
}

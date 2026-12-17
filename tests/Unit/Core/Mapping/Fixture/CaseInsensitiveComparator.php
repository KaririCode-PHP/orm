<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Mapping\Fixture;

use KaririCode\ORM\Contract\ValueObjectComparator;

final class CaseInsensitiveComparator implements ValueObjectComparator
{
    #[\Override]
    public function equal(mixed $a, mixed $b): bool
    {
        return is_string($a) && is_string($b) && strcasecmp($a, $b) === 0;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Core\Behavior\Fixture;

use KaririCode\ORM\Core\Behavior\UserContext;

/** The user of the request, which one worker changes between requests. */
final class SignedInUser implements UserContext
{
    public function __construct(public ?string $id) {}

    #[\Override]
    public function currentUserId(): ?string
    {
        return $this->id;
    }
}

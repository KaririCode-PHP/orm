<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

// ── UserContext ──────────────────────────────────────────────────────

/**
 * Provides the current user identifier for Blameable entities.
 *
 * Implement this interface in your application's authentication layer and
 * inject it into BlameableBehavior at bootstrap.
 *
 * Returns null when no authenticated user is present (e.g. CLI context).
 * BlameableBehavior will skip stamping when null is returned.
 */
interface UserContext
{
    public function currentUserId(): ?string;
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

// ── UserContext ──────────────────────────────────────────────────────

/**
 * Port to the application's authentication: the id of the user acting now,
 * which BlameableBehavior stamps.
 *
 * Preconditions: return null when no user is authenticated (CLI, jobs);
 * BlameableBehavior then stamps nothing.
 *
 * Thread-safety: implementations read request-scoped state; in a
 * long-running worker they must resolve the current request's user.
 *
 * Side effects: none expected.
 *
 * Example:
 *
 *     final class SessionUser implements UserContext
 *     {
 *         public function currentUserId(): ?string { return $this->auth->user()?->id; }
 *     }
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
interface UserContext
{
    public function currentUserId(): ?string;
}

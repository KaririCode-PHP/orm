<?php

declare(strict_types=1);

namespace KaririCode\ORM\Contract;

// ── Entity ───────────────────────────────────────────────────────────

/**
 * Marker contract for all ORM-managed domain entities.
 *
 * Entities are plain PHP objects (POPOs) — no persistence logic lives here.
 * The ORM discovers and manages them exclusively via PHP 8.4 Attributes and
 * the ClassMetadata registry (ADR-ORM-001 §2.1).
 *
 * Readonly enforcement: entities SHOULD declare all mapped properties as
 * readonly and expose mutations via named constructor methods (with*).
 * The ReadonlyHydrator bypasses readonly via Reflection solely during
 * hydration — never during application code execution.
 */
interface Entity
{
}

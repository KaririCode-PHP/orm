<?php

declare(strict_types=1);

namespace KaririCode\ORM\Relation;

// ── RelationLoadMode ─────────────────────────────────────────────────

/**
 * Controls how a relation is loaded when requested via RelationLoader.
 *
 * EAGER  — all related entities are fetched in a single batched SELECT
 *          alongside the parent query. Prevents N+1 for known access patterns.
 *
 * LAZY   — a PHP 8.4 lazy ghost object is returned immediately; the actual
 *          SELECT is deferred until the first property access on the proxy.
 *          Requires PHP 8.4's ReflectionClass::newLazyGhost().
 *
 * Backed enum justification (ARFA 1.3 E-003): string backing is required
 * because the fetch mode is specified in the #[Relation(fetch: 'eager')]
 * attribute — an external string contract between the developer and the ORM.
 */
enum RelationLoadMode: string
{
    case EAGER = 'eager';
    case LAZY  = 'lazy';
}

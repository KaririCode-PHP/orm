<?php

declare(strict_types=1);

namespace KaririCode\ORM\UnitOfWork;

// ── EntityState ──────────────────────────────────────────────────────

/**
 * Lifecycle state of an entity within the current Unit of Work.
 *
 * Transitions:
 *   new      → managed   : after persist() call
 *   managed  → managed   : dirty detection via snapshot comparison
 *   managed  → removed   : after remove() call
 *   removed  → (gone)    : after flush() DELETE
 *   detached             : after resetForRequest() — not tracked
 */
enum EntityState
{
    case New;
    case Managed;
    case Removed;
    case Detached;
}

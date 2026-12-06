<?php

declare(strict_types=1);

namespace KaririCode\ORM\UnitOfWork;

// ── EntityState ──────────────────────────────────────────────────────

/**
 * The lifecycle states of an entity in a unit of work: New after
 * persist(), Managed once loaded or flushed, Removed after remove(),
 * Detached after Session::resetForRequest().
 *
 * A description of the model: UnitOfWork keeps its own sets and no API
 * returns this enum yet.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `EntityState::Managed`
 *
 * References: ADR-014; SPEC-001 §4.
 */
enum EntityState
{
    case New;
    case Managed;
    case Removed;
    case Detached;
}

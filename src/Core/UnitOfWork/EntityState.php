<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\UnitOfWork;

// ── EntityState ──────────────────────────────────────────────────────

/**
 * The lifecycle states of an entity in a unit of work, as
 * UnitOfWork::stateOf() and Session::stateOf() report them.
 *
 * New: scheduled for INSERT by persist(), not flushed yet. Managed: loaded,
 * or flushed, and compared with its snapshot at the next flush (a restore
 * pending included). Removed: scheduled for deletion by remove() or
 * forceDelete(), not flushed yet. Detached: unknown to the unit of work,
 * because it was never persisted, its deletion was flushed, it was
 * streamed, or the unit of work was reset (Session::resetForRequest()).
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `$session->stateOf($order) === EntityState::Managed`
 *
 * References: ADR-014, ADR-018; SPEC-001 §4; Doctrine ORM 3.7, Working
 * with Objects (entity states).
 *
 * @api
 */
enum EntityState
{
    case New;
    case Managed;
    case Removed;
    case Detached;
}

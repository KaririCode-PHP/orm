<?php

declare(strict_types=1);

namespace KaririCode\ORM\Relation;

// ── RelationLoadMode ─────────────────────────────────────────────────

/**
 * The two ways a relation can be loaded: EAGER, one batched SELECT per
 * relation for many parents (RelationLoader::loadEager()); LAZY, a PHP 8.4
 * lazy ghost that queries on first access (RelationLoader::loadLazy()).
 *
 * The cases' values are the strings #[Relation(fetch:)] accepts, hence the
 * string backing (E-003). Neither the attribute nor the loader reads this
 * enum yet: the caller chooses the method.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `RelationLoadMode::from($relationMetadata->fetch)`
 *
 * References: Spec V4.3.3 §10, E-003; SPEC-001 §8; QD-V433-COMPLIANCE (findings).
 */
enum RelationLoadMode: string
{
    case EAGER = 'eager';
    case LAZY  = 'lazy';
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Relation;

// ── RelationLoadMode ─────────────────────────────────────────────────

/**
 * How #[Relation(fetch:)] loads a relation: EAGER, with the entities that
 * hold it, one batched SELECT per relation; LAZY (the default), on first
 * use: a ghost for a belongs_to, a LazyCollection for a to-many.
 *
 * The attribute takes a case or its value, hence the string backing
 * (E-003); RelationMetadata carries the case and
 * RelationLoader::attachRelations() applies it.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `#[Relation(type: Relation::BELONGS_TO, targetEntity: Author::class, foreignKey: 'author_id', fetch: RelationLoadMode::EAGER)]`
 *
 * References: Spec V4.3.3 §10, E-003; ADR-018; SPEC-001 §8.
 *
 * @api
 */
enum RelationLoadMode: string
{
    case EAGER = 'eager';
    case LAZY  = 'lazy';
}

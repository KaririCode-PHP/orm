<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Relation;

use KaririCode\ORM\Contract\Entity;

/**
 * What the RelationLoader and the repositories tell a unit of work about
 * what they read: the references, so a flush knows a belongs_to that changed
 * from one only read, and the entities that the session had already.
 *
 * Optional: the Core UnitOfWork has it. With a unit of work that has not,
 * the same is loaded and nothing is noted.
 *
 * Preconditions: the property is a belongs_to of a mapped class, already
 * assigned; the id is the one the ghost stands for; a known entity is the
 * one that the IdentityMap holds for the row.
 *
 * Thread-safety: confined to the unit of work that implements it.
 *
 * Side effects: keeps the reference or the id for as long as the entity
 * lives; writes nothing and reads no row.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Contract\Entity;
 * use KaririCode\ORM\Core\Relation\ReferenceTracker;
 *
 * $tracker = new class implements ReferenceTracker {
 *     public array $noted = [];
 *
 *     public function trackReference(Entity $entity, string $property): void
 *     {
 *         $this->noted[] = $property;
 *     }
 *
 *     public function trackGhost(Entity $ghost, mixed $id): void {}
 *
 *     public function trackKnown(Entity $entity): void {}
 * };
 *
 * $tracker->trackReference(new class implements Entity {}, 'customer');
 *
 * assert($tracker->noted === ['customer']);
 * ```
 *
 * References: ADR-010, ADR-018; SPEC-001 §4.4, §8.4, §8.5.
 *
 * @internal
 */
interface ReferenceTracker
{
    /** Notes what a belongs_to of $entity holds now as the reference its foreign key stands for. */
    public function trackReference(Entity $entity, string $property): void;

    /** Notes the id of a ghost, so a foreign key takes it without reading the row. */
    public function trackGhost(Entity $ghost, mixed $id): void;

    /** Notes that a read gives an entity that the IdentityMap had. One that a soft delete marked is managed again. */
    public function trackKnown(Entity $entity): void;
}

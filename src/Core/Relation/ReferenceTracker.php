<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Relation;

use KaririCode\ORM\Contract\Entity;

/**
 * What the RelationLoader tells a unit of work about the references it
 * loads, so a flush knows a belongs_to that changed from one only read.
 *
 * Optional: the Core UnitOfWork has it. With a unit of work that has not,
 * the loader loads the same and notes nothing.
 *
 * Preconditions: the property is a belongs_to of a mapped class, already
 * assigned; the id is the one the ghost stands for.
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
 * };
 *
 * $tracker->trackReference(new class implements Entity {}, 'customer');
 *
 * assert($tracker->noted === ['customer']);
 * ```
 *
 * References: ADR-018; SPEC-001 §8.4.
 *
 * @internal
 */
interface ReferenceTracker
{
    /** Notes what a belongs_to of $entity holds now as the reference its foreign key stands for. */
    public function trackReference(Entity $entity, string $property): void;

    /** Notes the id of a ghost, so a foreign key takes it without reading the row. */
    public function trackGhost(Entity $ghost, mixed $id): void;
}

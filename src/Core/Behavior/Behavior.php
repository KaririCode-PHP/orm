<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

// ── Behavior ─────────────────────────────────────────────────────────

/**
 * Extension point for logic that runs on every entity at flush:
 * BehaviorRegistry calls each registered behavior in registration order.
 *
 * UnitOfWork calls onPrePersist() for each new entity and onPreUpdate() for
 * each entity already changed, before the preFlush listeners and outside the
 * flush transaction; what a behavior sets is written by the same flush.
 * UnitOfWork::postLoad() calls onPostLoad() for every entity loaded from a
 * row, before the entity's #[PostLoad] methods.
 *
 * Preconditions: a behavior decides itself which entities it acts on (the
 * stock ones look for their attribute) and leaves the others untouched.
 *
 * Thread-safety: implementations should keep no per-entity state; the stock
 * ones cache only attribute lookups per class.
 *
 * Side effects: those of the implementation, normally on the entity alone.
 *
 * Example:
 *
 *     final class SlugBehavior implements Behavior
 *     {
 *         public function onPrePersist(Entity $entity, ClassMetadata $meta): void { ... }
 *         public function onPreUpdate(Entity $entity, ClassMetadata $meta): void {}
 *         public function onPostLoad(Entity $entity, ClassMetadata $meta): void {}
 *     }
 *
 * References: SPEC-001 §3.3, §4.1.
 *
 * @api
 */
interface Behavior
{
    /**
     * Called before an entity is INSERTed.
     * Mutate entity properties here (e.g. set createdAt).
     */
    public function onPrePersist(Entity $entity, ClassMetadata $meta): void;

    /**
     * Called before an entity is UPDATEd.
     * Mutate entity properties here (e.g. set updatedAt).
     */
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void;

    /**
     * Called after an entity is loaded from the database.
     * Use for post-hydration transformations only — do not trigger DB queries here.
     */
    public function onPostLoad(Entity $entity, ClassMetadata $meta): void;
}

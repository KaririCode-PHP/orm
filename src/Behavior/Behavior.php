<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── Behavior ─────────────────────────────────────────────────────────

/**
 * Contract for pluggable entity behaviors (lifecycle hooks run by BehaviorRegistry).
 *
 * Behaviors are stateless — all entity state is accessed through the
 * provided Entity and ClassMetadata. BehaviorRegistry collects
 * all registered behaviors and calls them in registration order during
 * UnitOfWork flush.
 *
 * To create a custom behavior:
 *
 *   final class AuditBehavior implements Behavior
 *   {
 *       public function onPrePersist(Entity $entity, ClassMetadata $meta): void
 *       {
 *           // stamp audit fields
 *       }
 *   }
 *
 *   $registry->register(new AuditBehavior());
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

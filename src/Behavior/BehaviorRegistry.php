<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── BehaviorRegistry ─────────────────────────────────────────────────

/**
 * Collects Behavior implementations and dispatches lifecycle events.
 *
 * Called by UnitOfWork during flush to run all registered behaviors
 * in registration order. Behaviors are global (apply to all entities) unless
 * filtered by implementing a class-level check inside onPrePersist/onPreUpdate.
 *
 * For attribute-driven behaviors (Timestampable, Blameable) the handler
 * checks for the attribute's presence internally via ClassMetadata.
 */
final class BehaviorRegistry
{
    /** @var list<Behavior> */
    private array $behaviors = [];

    /** Current actor identifier — set by Blameable infrastructure. */
    private ?string $actorId = null;

    public function register(Behavior $behavior): void
    {
        $this->behaviors[] = $behavior;
    }

    /**
     * Sets the current actor ID for Blameable and Auditable behaviors.
     * Call this at request bootstrap (e.g. after authentication resolves the user).
     */
    public function setActorId(?string $actorId): void
    {
        $this->actorId = $actorId;
    }

    public function currentActorId(): ?string
    {
        return $this->actorId;
    }

    public function runPrePersist(Entity $entity, ClassMetadata $meta): void
    {
        foreach ($this->behaviors as $behavior) {
            $behavior->onPrePersist($entity, $meta);
        }
    }

    public function runPreUpdate(Entity $entity, ClassMetadata $meta): void
    {
        foreach ($this->behaviors as $behavior) {
            $behavior->onPreUpdate($entity, $meta);
        }
    }

    public function runPostLoad(Entity $entity, ClassMetadata $meta): void
    {
        foreach ($this->behaviors as $behavior) {
            $behavior->onPostLoad($entity, $meta);
        }
    }

    /** Returns true when at least one behavior is registered. */
    public function isEmpty(): bool
    {
        return $this->behaviors === [];
    }
}

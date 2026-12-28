<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

// ── BehaviorRegistry ─────────────────────────────────────────────────

/**
 * Ordered set of Behavior instances that UnitOfWork runs at flush, and the
 * holder of the actor id that audit rows record.
 *
 * runPrePersist() and runPreUpdate() call every behavior in registration
 * order. The actor set with setActorId() is what AuditableBehavior writes as
 * actor_id; BlameableBehavior takes its user from UserContext instead.
 * runPostLoad() runs from UnitOfWork::postLoad() for every loaded entity.
 *
 * Preconditions: register behaviors at boot, before the first flush.
 *
 * Thread-safety: one registry per Session; setActorId() is per-request state,
 * so reset it at the start of each request in a long-running worker.
 *
 * Side effects: none of its own; those of the behaviors it runs.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
 * use KaririCode\ORM\Core\Behavior\TimestampableBehavior;
 *
 * $behaviors = new BehaviorRegistry();
 * assert($behaviors->isEmpty());
 *
 * $behaviors->register(new TimestampableBehavior());
 * $behaviors->setActorId('u-42');
 *
 * assert(!$behaviors->isEmpty() && $behaviors->currentActorId() === 'u-42');
 * ```
 *
 * References: SPEC-001 §3.3, §4.1.
 *
 * @api
 */
final class BehaviorRegistry
{
    /** @var list<Behavior> */
    private array $behaviors = [];

    /** The actor AuditableBehavior writes as actor_id; the application sets it. */
    private ?string $actorId = null;

    public function register(Behavior $behavior): void
    {
        $this->behaviors[] = $behavior;
    }

    /**
     * Records the actor id that audit rows carry (AuditableBehavior); BlameableBehavior
     * reads UserContext instead. Call it once authentication resolves the user.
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

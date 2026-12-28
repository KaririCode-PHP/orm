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
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\Behavior;
 * use KaririCode\ORM\Core\Behavior\BehaviorRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\ClassMetadata;
 *
 * final class TrimName implements Behavior
 * {
 *     public function onPrePersist(EntityContract $entity, ClassMetadata $meta): void
 *     {
 *         $entity->name = trim($entity->name);
 *     }
 *
 *     public function onPreUpdate(EntityContract $entity, ClassMetadata $meta): void {}
 *
 *     public function onPostLoad(EntityContract $entity, ClassMetadata $meta): void {}
 * }
 * #[Entity(table: 'customers')]
 * final class Customer implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     #[Column] public string $name = '  Ana Souza ';
 * }
 *
 * $behaviors = new BehaviorRegistry();
 * $behaviors->register(new TrimName());
 * $customer = new Customer();
 * $behaviors->runPrePersist($customer, (new AttributeReader())->read(Customer::class));
 *
 * assert($customer->name === 'Ana Souza');
 * ```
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

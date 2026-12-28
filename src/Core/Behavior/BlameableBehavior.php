<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

// ── BlameableBehavior ────────────────────────────────────────────────

/**
 * Stamps the current user on #[Blameable] entities: createdBy and updatedBy
 * on INSERT, updatedBy on UPDATE.
 *
 * The user comes from UserContext::currentUserId(); when it returns null
 * (CLI, queue workers) nothing is stamped. Entities without the attribute
 * are skipped. Runs before the flush transaction, so the values are written
 * by the same flush.
 *
 * Preconditions: register it in the BehaviorRegistry with a UserContext.
 *
 * Thread-safety: keeps a per-class cache of the attribute lookup; the user
 * is read on each call, so one instance serves every request.
 *
 * Side effects: writes the stamped properties of the entity.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\Blameable;
 * use KaririCode\ORM\Core\Behavior\BlameableBehavior;
 * use KaririCode\ORM\Core\Behavior\UserContext;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'invoices'), Blameable(createdByProperty: 'author')]
 * final class Invoice implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     public ?string $author = null;
 *     public ?string $updatedBy = null;
 * }
 *
 * $user = new class implements UserContext {
 *     public function currentUserId(): string
 *     {
 *         return 'u-7';
 *     }
 * };
 * $invoice = new Invoice();
 * $invoice->author = 'u-42';
 * $meta = (new AttributeReader())->read(Invoice::class);
 * (new BlameableBehavior($user))->onPreUpdate($invoice, $meta);
 *
 * assert($invoice->author === 'u-42' && $invoice->updatedBy === 'u-7');
 * ```
 *
 * References: SPEC-001 §3.3.
 *
 * @api
 */
final class BlameableBehavior implements Behavior
{
    /** @var array<class-string, Blameable|false> */
    private array $attrCache = [];

    public function __construct(private readonly UserContext $userContext) {}

    #[\Override]
    public function onPrePersist(Entity $entity, ClassMetadata $meta): void
    {
        $attr   = $this->resolveAttr($entity);
        $userId = $this->userContext->currentUserId();

        if ($attr === null || $userId === null) {
            return;
        }

        $this->setProperty(entity: $entity, property: $attr->createdByProperty, value: $userId);
        $this->setProperty(entity: $entity, property: $attr->updatedByProperty, value: $userId);
    }

    #[\Override]
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void
    {
        $attr   = $this->resolveAttr($entity);
        $userId = $this->userContext->currentUserId();

        if ($attr === null || $userId === null) {
            return;
        }

        $this->setProperty(entity: $entity, property: $attr->updatedByProperty, value: $userId);
    }

    #[\Override]
    public function onPostLoad(Entity $entity, ClassMetadata $meta): void {}

    // ── Private ──────────────────────────────────────────────────────────

    private function resolveAttr(Entity $entity): ?Blameable
    {
        $class = $entity::class;
        if (!isset($this->attrCache[$class])) {
            $ref   = new \ReflectionClass($class);
            $attrs = $ref->getAttributes(Blameable::class);
            $this->attrCache[$class] = $attrs !== [] ? $attrs[0]->newInstance() : false;
        }
        $cached = $this->attrCache[$class];
        return $cached === false ? null : $cached;
    }

    private function setProperty(Entity $entity, string $property, mixed $value): void
    {
        $ref = new \ReflectionClass($entity);
        if (!$ref->hasProperty($property)) {
            return;
        }
        $ref->getProperty($property)->setValue($entity, $value);
    }
}

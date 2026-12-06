<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── BlameableBehavior ────────────────────────────────────────────────

/**
 * Stamps createdBy on INSERT and updatedBy on INSERT + UPDATE.
 *
 * Only acts on entities decorated with #[Blameable].
 * Silently skips when UserContext::currentUserId() returns null —
 * appropriate for CLI and background jobs.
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

        $this->setProperty($entity, $attr->createdByProperty, $userId);
        $this->setProperty($entity, $attr->updatedByProperty, $userId);
    }

    #[\Override]
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void
    {
        $attr   = $this->resolveAttr($entity);
        $userId = $this->userContext->currentUserId();

        if ($attr === null || $userId === null) {
            return;
        }

        $this->setProperty($entity, $attr->updatedByProperty, $userId);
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

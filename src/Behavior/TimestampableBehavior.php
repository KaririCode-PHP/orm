<?php

declare(strict_types=1);

namespace KaririCode\ORM\Behavior;

use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Mapping\ClassMetadata;

// ── TimestampableBehavior ────────────────────────────────────────────

/**
 * Stamps createdAt on INSERT and updatedAt on INSERT + UPDATE.
 *
 * Only acts on entities decorated with #[Timestampable].
 * Uses ReflectionProperty to write to readonly properties without
 * breaking immutability guarantees for external callers.
 */
final class TimestampableBehavior implements Behavior
{
    /** @var array<class-string, Timestampable|false> */
    private array $attrCache = [];

    #[\Override]
    public function onPrePersist(Entity $entity, ClassMetadata $meta): void
    {
        $attr = $this->resolveAttr($entity);
        if ($attr === null) {
            return;
        }

        $now = new \DateTimeImmutable();
        $this->setProperty($entity, $attr->createdAtProperty, $now);
        $this->setProperty($entity, $attr->updatedAtProperty, $now);
    }

    #[\Override]
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void
    {
        $attr = $this->resolveAttr($entity);
        if ($attr === null) {
            return;
        }

        $this->setProperty($entity, $attr->updatedAtProperty, new \DateTimeImmutable());
    }

    #[\Override]
    public function onPostLoad(Entity $entity, ClassMetadata $meta): void
    {
        // No post-load action needed for timestamps
    }

    // ── Private ──────────────────────────────────────────────────────────

    private function resolveAttr(Entity $entity): ?Timestampable
    {
        $class = $entity::class;
        if (!isset($this->attrCache[$class])) {
            $ref   = new \ReflectionClass($class);
            $attrs = $ref->getAttributes(Timestampable::class);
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
        $prop = $ref->getProperty($property);
        $prop->setValue($entity, $value);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Behavior;

use Psr\Clock\ClockInterface;
use KaririCode\ORM\Core\Clock\UtcClock;
use KaririCode\ORM\Contract\Entity;
use KaririCode\ORM\Core\Mapping\ClassMetadata;

// ── TimestampableBehavior ────────────────────────────────────────────

/**
 * Stamps the time on #[Timestampable] entities: createdAt and updatedAt on
 * INSERT (the same instant), updatedAt on UPDATE.
 *
 * The value is the current instant in UTC, whatever default_timezone says.
 * UnitOfWork runs it only on entities that were already changed, so an
 * untouched entity keeps its updatedAt and causes no write. Entities
 * without the attribute are skipped.
 *
 * Preconditions: register it in the BehaviorRegistry; the stamped
 * properties are mutable.
 *
 * Thread-safety: keeps a per-class cache of the attribute lookup only.
 *
 * Side effects: writes the stamped properties of the entity.
 *
 * Example: `$behaviors->register(new TimestampableBehavior());`
 *
 * References: SPEC-001 §3.3, §4.1; ADR-014.
 *
 * @api
 */
final class TimestampableBehavior implements Behavior
{
    /** @var array<class-string, Timestampable|false> */
    private array $attrCache = [];

    /** @param ClockInterface $clock the instant stamped; UTC system time by default (ADR-020) */
    public function __construct(
        private readonly ClockInterface $clock = new UtcClock(),
    ) {}

    #[\Override]
    public function onPrePersist(Entity $entity, ClassMetadata $meta): void
    {
        $attr = $this->resolveAttr($entity);
        if ($attr === null) {
            return;
        }

        $now = $this->clock->now();
        $this->setProperty(entity: $entity, property: $attr->createdAtProperty, value: $now);
        $this->setProperty(entity: $entity, property: $attr->updatedAtProperty, value: $now);
    }

    #[\Override]
    public function onPreUpdate(Entity $entity, ClassMetadata $meta): void
    {
        $attr = $this->resolveAttr($entity);
        if ($attr === null) {
            return;
        }

        $this->setProperty(entity: $entity, property: $attr->updatedAtProperty, value: $this->clock->now());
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

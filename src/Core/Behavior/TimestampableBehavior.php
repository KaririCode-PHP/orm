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
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Behavior\Timestampable;
 * use KaririCode\ORM\Core\Behavior\TimestampableBehavior;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use Psr\Clock\ClockInterface;
 *
 * #[Entity(table: 'orders'), Timestampable]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id = 1;
 *     public ?DateTimeImmutable $createdAt = null;
 *     public ?DateTimeImmutable $updatedAt = null;
 * }
 *
 * $clock = new class implements ClockInterface {
 *     public function now(): DateTimeImmutable
 *     {
 *         return new DateTimeImmutable('2026-12-06 10:00 UTC');
 *     }
 * };
 * $order = new Order();
 * $meta = (new AttributeReader())->read(Order::class);
 * (new TimestampableBehavior($clock))->onPreUpdate($order, $meta);
 *
 * assert($order->createdAt === null && $order->updatedAt?->format('H:i') === '10:00');
 * ```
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

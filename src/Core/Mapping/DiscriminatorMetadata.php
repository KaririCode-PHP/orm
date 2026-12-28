<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Mapping;

// ── DiscriminatorMetadata ────────────────────────────────────────────

/**
 * The #[Discriminator] of a single-table hierarchy: the discriminator
 * column, the map of its values to the hierarchy's classes, with lookups in
 * both directions, and the root class that declares it.
 *
 * Every class of the hierarchy carries it: a row is hydrated as the class
 * its value names, an INSERT writes the value of the entity's class, and a
 * query for a subclass selects the values of that class and its own
 * subclasses (valuesFor()).
 *
 * Preconditions: map values are the root or its subclasses.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Discriminator;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 *
 * #[Entity(table: 'events')]
 * #[Discriminator(column: 'kind', map: ['email' => EmailEvent::class])]
 * abstract class Event implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 * final class EmailEvent extends Event {}
 *
 * $discriminator = (new AttributeReader())->read(EmailEvent::class)->discriminator;
 *
 * assert($discriminator?->resolveClass('email') === EmailEvent::class);
 * assert($discriminator->resolveValue(EmailEvent::class) === 'email');
 * ```
 *
 * References: ADR-018; SPEC-001 §3.4; Doctrine ORM 3.7, Inheritance
 * Mapping (Single Table Inheritance).
 *
 * @api
 */
final class DiscriminatorMetadata
{
    /**
     * @param array<int|string, class-string> $map values to classes; PHP turns a numeric value into an integer key
     * @param class-string                $rootClass
     */
    public function __construct(
        public readonly string $column,
        public readonly array  $map,
        public readonly string $rootClass,
    ) {}

    /**
     * The values a query for $class selects: its own and its subclasses'.
     *
     * @param class-string $class
     * @return list<string>
     */
    public function valuesFor(string $class): array
    {
        return array_map(strval(...), array_keys(array_filter($this->map, static fn(string $mapped): bool => is_a(object_or_class: $mapped, class: $class, allow_string: true))));
    }

    /** @return class-string|null */
    public function resolveClass(string $value): ?string
    {
        return $this->map[$value] ?? null;
    }

    /** The value of $class, as a string even when PHP made a numeric value an integer key. */
    public function resolveValue(string $class): ?string
    {
        $value = array_search(needle: $class, haystack: $this->map, strict: true);

        return $value === false ? null : strval($value);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── TypeConversionFailedException ────────────────────────────────────

/**
 * A stored value a type converter could not convert to the property.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements HydrationException, one
 * `catch` for its block.
 * Family Runtime; code 5212 (OrmCode::TypeConversionFailed).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Attribute\Column;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\TypeConversionFailedException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] public DateTimeImmutable $placedAt;
 * }
 *
 * $metadata = (new AttributeReader())->read(Order::class);
 * $hydrator = new ReadonlyHydrator(new TypeRegistry());
 *
 * try {
 *     $hydrator->hydrate($metadata, ['id' => 1, 'placed_at' => 'not a date']);
 * } catch (TypeConversionFailedException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->property === 'placedAt');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class TypeConversionFailedException extends RuntimeBase implements HydrationException
{
    /** The type the failure concerns. */
    public private(set) string $type = '';

    /** The type of the value that was refused, never the value (E-047). */
    public private(set) string $valueType = '';

    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::TypeConversionFailed, message: $message, previous: $previous);
    }

    /** The value itself is not included in the message (E-047). */
    public static function storedValue(string $type, mixed $value, string $class, string $property): self
    {
        $failure = new self("Type converter '{$type}' could not convert the stored value of {$class}::\${$property}.");
        $failure->type = $type;
        $failure->valueType = get_debug_type($value);
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}

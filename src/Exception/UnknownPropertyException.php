<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── UnknownPropertyException ─────────────────────────────────────────

/**
 * A property name the entity does not map.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5225 (OrmCode::UnknownProperty).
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
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Bulk\BulkOperator;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Hydration\ReadonlyHydrator;
 * use KaririCode\ORM\Core\Hydration\TypeRegistry;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Core\Mapping\MetadataRegistry;
 * use KaririCode\ORM\Exception\UnknownPropertyException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $bulk = new BulkOperator(
 *     $db, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()),
 * );
 *
 * try {
 *     $bulk->update([new Order()], ['totalCents']);
 * } catch (UnknownPropertyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->property === 'totalCents');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownPropertyException extends ValidationBase implements QueryDefinitionException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownProperty, message: $message, previous: $previous);
    }

    public static function named(string $class, string $property): self
    {
        $failure = new self("{$class} has no mapped property " . self::quote($property) . '.');
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── MissingIdPropertyException ───────────────────────────────────────

/**
 * An entity with no #[Id] property.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5202 (OrmCode::MissingIdProperty).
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
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\MissingIdPropertyException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Column] public string $number;
 * }
 *
 * try {
 *     (new AttributeReader())->read(Order::class);
 * } catch (MissingIdPropertyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Order::class);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class MissingIdPropertyException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MissingIdProperty, message: $message, previous: $previous);
    }

    public static function on(string $class): self
    {
        $failure = new self("{$class} has no #[Id] property.");
        $failure->class = $class;

        return $failure;
    }
}

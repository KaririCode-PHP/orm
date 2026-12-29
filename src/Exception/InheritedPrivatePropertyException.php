<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── InheritedPrivatePropertyException ────────────────────────────────

/**
 * A single-table subclass of a class whose mapped property is private.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5350 (OrmCode::InheritedPrivateProperty).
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
 * use KaririCode\ORM\Attribute\Discriminator;
 * use KaririCode\ORM\Attribute\Entity;
 * use KaririCode\ORM\Attribute\Id;
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\InheritedPrivatePropertyException;
 *
 * #[Entity(table: 'payments')]
 * #[Discriminator(column: 'kind', map: ['pix' => PixPayment::class])]
 * abstract class Payment implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Column] private int $cents;
 * }
 * final class PixPayment extends Payment {}
 *
 * try {
 *     (new AttributeReader())->read(PixPayment::class);
 * } catch (InheritedPrivatePropertyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->property === 'cents');
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InheritedPrivatePropertyException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The mapped property the failure concerns. */
    public private(set) string $property = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InheritedPrivateProperty, message: $message, previous: $previous);
    }

    public static function named(string $class, string $property): self
    {
        $failure = new self("{$class} is a single-table subclass of a class whose mapped property \${$property} is private, which reflection hides from subclasses: declare it protected or public.");
        $failure->class = $class;
        $failure->property = $property;

        return $failure;
    }
}

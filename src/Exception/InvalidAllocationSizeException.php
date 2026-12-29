<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── InvalidAllocationSizeException ───────────────────────────────────

/**
 * An #[Id] allocationSize below 1.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5343 (OrmCode::InvalidAllocationSize).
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
 * use KaririCode\ORM\Core\Mapping\AttributeReader;
 * use KaririCode\ORM\Exception\InvalidAllocationSizeException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id(strategy: 'sequence', allocationSize: 0)] public int $id;
 * }
 *
 * try {
 *     (new AttributeReader())->read(Order::class);
 * } catch (InvalidAllocationSizeException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Order::class);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidAllocationSizeException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidAllocationSize, message: $message, previous: $previous);
    }

    public static function on(string $class): self
    {
        $failure = new self("{$class}: the #[Id] allocationSize must be at least 1.");
        $failure->class = $class;

        return $failure;
    }
}

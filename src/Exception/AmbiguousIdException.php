<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── AmbiguousIdException ─────────────────────────────────────────────

/**
 * An entity that declares more than one #[Id].
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5203 (OrmCode::AmbiguousId).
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
 * use KaririCode\ORM\Exception\AmbiguousIdException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 *     #[Id] public string $number;   // a composite key takes #[CompositeId]
 * }
 *
 * try {
 *     (new AttributeReader())->read(Order::class);
 * } catch (AmbiguousIdException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Order::class);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class AmbiguousIdException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::AmbiguousId, message: $message, previous: $previous);
    }

    public static function on(string $class): self
    {
        $failure = new self("{$class} declares more than one #[Id]; use #[CompositeId] for composite keys.");
        $failure->class = $class;

        return $failure;
    }
}

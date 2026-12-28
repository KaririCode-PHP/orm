<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── UnknownIdStrategyException ───────────────────────────────────────

/**
 * An #[Id] strategy other than 'assigned', 'identity' or 'sequence'.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5341 (OrmCode::UnknownIdStrategy).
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
 * use KaririCode\ORM\Exception\UnknownIdStrategyException;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id(strategy: 'uuid7')] public string $id;
 * }
 *
 * try {
 *     (new AttributeReader())->read(Order::class);
 * } catch (UnknownIdStrategyException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Order::class);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnknownIdStrategyException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnknownIdStrategy, message: $message, previous: $previous);
    }

    /** The rejected strategy is not repeated in the message (E-047). */
    public static function on(string $class): self
    {
        $failure = new self("{$class}: the #[Id] strategy must be 'assigned', 'identity' or 'sequence'.");
        $failure->class = $class;

        return $failure;
    }
}

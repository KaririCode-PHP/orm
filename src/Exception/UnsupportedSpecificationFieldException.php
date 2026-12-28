<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── UnsupportedSpecificationFieldException ───────────────────────────

/**
 * A specification field the entity's specifications do not support.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements SpecificationException, one
 * `catch` for its block.
 * Family Validation; code 5301 (OrmCode::UnsupportedSpecificationField).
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
 * use KaririCode\ORM\Contract\Entity as EntityContract;
 * use KaririCode\ORM\Core\Query\SqlFragment;
 * use KaririCode\ORM\Core\Specification\AbstractSpecification;
 * use KaririCode\ORM\Exception\UnsupportedSpecificationFieldException;
 *
 * final class Order implements EntityContract {}
 *
 * final class FieldIs extends AbstractSpecification
 * {
 *     public function __construct(private readonly string $field, private readonly string $value)
 *     {
 *         if ($field !== 'status') {
 *             throw UnsupportedSpecificationFieldException::named(Order::class, $field);
 *         }
 *     }
 *     public function isSatisfiedBy(EntityContract $entity): bool { return false; }
 *     public function toSqlFragment(): SqlFragment
 *     {
 *         return SqlFragment::of("{$this->field} = :value", ['value' => $this->value]);
 *     }
 * }
 *
 * try {
 *     new FieldIs('password', 'x');
 * } catch (UnsupportedSpecificationFieldException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->field === 'password');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class UnsupportedSpecificationFieldException extends ValidationBase implements SpecificationException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The specification field the failure concerns. */
    public private(set) string $field = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::UnsupportedSpecificationField, message: $message, previous: $previous);
    }

    public static function named(string $class, string $field): self
    {
        $failure = new self("{$class} specifications do not support the field " . self::quote($field) . '.');
        $failure->class = $class;
        $failure->field = $field;

        return $failure;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── InvalidSpecificationValueException ───────────────────────────────

/**
 * A specification value of a type its field does not accept.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements SpecificationException, one
 * `catch` for its block.
 * Family Validation; code 5302 (OrmCode::InvalidSpecificationValue).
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
 * use KaririCode\ORM\Exception\InvalidSpecificationValueException;
 *
 * final class Order implements EntityContract {}
 *
 * final class StatusIs extends AbstractSpecification
 * {
 *     public function __construct(private readonly mixed $status)
 *     {
 *         if (!is_string($status)) {
 *             throw InvalidSpecificationValueException::forField('status', $status);
 *         }
 *     }
 *     public function isSatisfiedBy(EntityContract $entity): bool { return false; }
 *     public function toSqlFragment(): SqlFragment
 *     {
 *         return SqlFragment::of('status = :status', ['status' => $this->status]);
 *     }
 * }
 *
 * try {
 *     new StatusIs(['paid']);
 * } catch (InvalidSpecificationValueException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->valueType === 'array');
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidSpecificationValueException extends ValidationBase implements SpecificationException
{
    /** The specification field the failure concerns. */
    public private(set) string $field = '';

    /** The type of the value that was refused, never the value (E-047). */
    public private(set) string $valueType = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidSpecificationValue, message: $message, previous: $previous);
    }

    /** The rejected value is not echoed (E-047). */
    public static function forField(string $field, mixed $value): self
    {
        $failure = new self('Invalid value for specification field ' . self::quote($field) . '.');
        $failure->field = $field;
        $failure->valueType = get_debug_type($value);

        return $failure;
    }
}

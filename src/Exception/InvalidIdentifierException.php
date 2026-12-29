<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── InvalidIdentifierException ───────────────────────────────────────

/**
 * A column identifier that is not a plain, optionally table-qualified, name.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5227 (OrmCode::InvalidIdentifier).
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
 * use KaririCode\ORM\Core\Query\QueryBuilder;
 * use KaririCode\ORM\Exception\InvalidIdentifierException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * $query = new QueryBuilder((new AttributeReader())->read(Order::class));
 *
 * try {
 *     $query->where('id; DROP TABLE orders', '=', 1);
 * } catch (InvalidIdentifierException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::InvalidIdentifier->value);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidIdentifierException extends ValidationBase implements QueryDefinitionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidIdentifier, message: $message, previous: $previous);
    }

    /** The rejected identifier is not echoed (E-047). */
    public static function given(): self
    {
        return new self('Column identifiers must match [A-Za-z_][A-Za-z0-9_]* (optionally table-qualified).');
    }
}

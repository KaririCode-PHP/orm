<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;
use KaririCode\ORM\Core\Query\UnsafeQueryRule;

/**
 * The ORM refused a query or a bulk write that could leave its scope; $rule
 * says which rule it kept.
 *
 * Preconditions: thrown before accepting an unsafe operation.
 * Thread-safety: immutable once built.
 * Side effects: none.
 * Example: `throw UnsafeQueryException::operatorNotAllowed();`
 * References: ADR-022, ADR-024.
 *
 * @api
 */
final class UnsafeQueryException extends RuntimeBase implements QueryDefinitionException
{
    private function __construct(
        public readonly UnsafeQueryRule $rule,
        string $message,
    ) {
        parent::__construct(errorCode: OrmCode::UnsafeQuery, message: $message);
    }

    public static function operatorNotAllowed(): self
    {
        return new self(UnsafeQueryRule::Operator, 'A condition uses an operator outside the allowed comparisons.');
    }

    public static function columnNotPlain(): self
    {
        return new self(UnsafeQueryRule::ColumnExpression, 'A selected column is not a plain column name.');
    }

    public static function bindingCollision(): self
    {
        return new self(UnsafeQueryRule::BindingCollision, 'Two conditions bind the same parameter name.');
    }

    public static function specificationWidensScope(): self
    {
        return new self(UnsafeQueryRule::ScopeWideningSpecification, 'A specification starts with OR, or with AND on a tenant-scoped table, and would widen the query beyond its scope.');
    }

    public static function upsertColumnsNotWritable(): self
    {
        return new self(UnsafeQueryRule::UpsertColumns, 'An upsert names a conflict or update column that the entity cannot write.');
    }

    public static function bulkOnVersionedEntity(): self
    {
        return new self(UnsafeQueryRule::BulkOnVersionedEntity, 'Bulk writes skip optimistic locking and read-only rules; write this entity through the session.');
    }

    public static function bulkOnMixedEntities(): self
    {
        return new self(UnsafeQueryRule::BulkOnMixedEntities, 'A bulk write takes the entities of one class, none of them an aggregate root.');
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── BulkInsertNoColumnsException ─────────────────────────────────────

/**
 * A bulk insert for an entity with no insertable column.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5224 (OrmCode::BulkInsertNoColumns).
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
 * use KaririCode\ORM\Exception\BulkInsertNoColumnsException;
 *
 * #[Entity(table: 'tickets')]
 * final class Ticket implements EntityContract
 * {
 *     #[Id(strategy: 'identity')] public int $id;   // the database makes the only column
 * }
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $bulk = new BulkOperator(
 *     $db, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()),
 * );
 *
 * try {
 *     $bulk->insert([new Ticket()]);
 * } catch (BulkInsertNoColumnsException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->class === Ticket::class);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class BulkInsertNoColumnsException extends ValidationBase implements QueryDefinitionException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::BulkInsertNoColumns, message: $message, previous: $previous);
    }

    public static function forEntity(string $class): self
    {
        $failure = new self("Bulk insert for {$class} has no insertable columns.");
        $failure->class = $class;

        return $failure;
    }
}

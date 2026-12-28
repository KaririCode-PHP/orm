<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ValidationException as ValidationBase;

// ── InvalidChunkSizeException ────────────────────────────────────────

/**
 * A chunk size below 1.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements QueryDefinitionException, one
 * `catch` for its block.
 * Family Validation; code 5331 (OrmCode::InvalidChunkSize).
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
 * use KaririCode\ORM\Exception\InvalidChunkSizeException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $bulk = new BulkOperator(
 *     $db, new MetadataRegistry(new AttributeReader()), new ReadonlyHydrator(new TypeRegistry()),
 * );
 * #[Entity(table: 'orders')]
 * final class Order implements EntityContract
 * {
 *     #[Id] public int $id;
 * }
 *
 * try {
 *     $bulk->insert([new Order()], chunkSize: 0);
 * } catch (InvalidChunkSizeException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::InvalidChunkSize->value);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class InvalidChunkSizeException extends ValidationBase implements QueryDefinitionException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::InvalidChunkSize, message: $message, previous: $previous);
    }

    /** The rejected value is not repeated in the message (E-047). */
    public static function belowOne(): self
    {
        return new self('chunkSize must be at least 1.');
    }

    public static function sizeBelowOne(): self
    {
        return new self('size must be at least 1.');
    }

    public static function limitBelowOne(): self
    {
        return new self('limit must be at least 1.');
    }
}

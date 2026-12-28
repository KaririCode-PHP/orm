<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── TableNotIntrospectableException ──────────────────────────────────

/**
 * A table the entity generator cannot read from information_schema.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5204 (OrmCode::TableNotIntrospectable).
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
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Schema\EntityGenerator;
 * use KaririCode\ORM\Exception\OrmCode;
 * use KaririCode\ORM\Exception\TableNotIntrospectableException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 *
 * try {
 *     (new EntityGenerator($db))->generateEntity('missing', 'main');
 * } catch (TableNotIntrospectableException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::TableNotIntrospectable->value);
 * ```
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class TableNotIntrospectableException extends ConfigurationBase implements MappingException
{
    /** The schema that was introspected. */
    public private(set) string $schema = '';

    /** The table that was introspected. */
    public private(set) string $table = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::TableNotIntrospectable, message: $message, previous: $previous);
    }

    public static function named(string $schema, string $table): self
    {
        $failure = new self("Table '{$schema}.{$table}' was not found in information_schema or has no columns.");
        $failure->schema = $schema;
        $failure->table = $table;

        return $failure;
    }
}

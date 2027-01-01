<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── EntityFileNotWrittenException ────────────────────────────────────

/**
 * The file of a generated entity that could not be written: its directory
 * cannot be created or written to, or the disk is full.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5355 (OrmCode::EntityFileNotWritten).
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
 * use KaririCode\ORM\Exception\EntityFileNotWrittenException;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $db->execute('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
 *
 * try {
 *     (new EntityGenerator($db))->generateEntity('orders', 'main', directory: __FILE__);   // a file, not a directory
 * } catch (EntityFileNotWrittenException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->className === 'Orders');
 * ```
 *
 * References: ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class EntityFileNotWrittenException extends ConfigurationBase implements MappingException
{
    /** The directory the file goes to. */
    public private(set) string $directory = '';

    /** The short name of the generated class. */
    public private(set) string $className = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::EntityFileNotWritten, message: $message, previous: $previous);
    }

    public static function inDirectory(string $directory, string $className): self
    {
        $failure = new self("The file of entity '{$className}' could not be written: check that its directory exists and can be written to.");
        $failure->directory = $directory;
        $failure->className = $className;

        return $failure;
    }
}

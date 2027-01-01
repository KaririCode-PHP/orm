<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationFileNotWrittenException ─────────────────────────────────

/**
 * The file of a generated migration that could not be written: its
 * directory cannot be created or written to, or the disk is full.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one `catch`
 * for its block.
 * Family Runtime; code 5299 (OrmCode::MigrationFileNotWritten).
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
 * use KaririCode\ORM\Core\Migration\MigrationGenerator;
 * use KaririCode\ORM\Exception\MigrationFileNotWrittenException;
 *
 * try {
 *     (new MigrationGenerator())->blank('add orders', __FILE__);   // a file, not a directory
 * } catch (MigrationFileNotWrittenException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->directory === __FILE__);
 * ```
 *
 * References: ADR-022, ADR-023; SPEC-001 §13.
 *
 * @api
 */
final class MigrationFileNotWrittenException extends RuntimeBase implements MigrationException
{
    /** The directory the file goes to. */
    public private(set) string $directory = '';

    /** The version of the migration. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationFileNotWritten, message: $message, previous: $previous);
    }

    public static function inDirectory(string $directory, string $version): self
    {
        $failure = new self("The file of migration '{$version}' could not be written: check that its directory exists and can be written to.");
        $failure->directory = $directory;
        $failure->version = $version;

        return $failure;
    }
}

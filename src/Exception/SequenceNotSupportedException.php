<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── SequenceNotSupportedException ────────────────────────────────────

/**
 * An id from a sequence on a driver without sequences.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MappingException, one `catch`
 * for its block.
 * Family Configuration; code 5342 (OrmCode::SequenceNotSupported).
 *
 * Preconditions: messages name classes, properties, columns and versions from
 * the mapping or the migration, never request data (E-047).
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: `$session->flush()` of an entity whose #[Id] takes a sequence, on
 * SQLite, throws byDriver(Order::class, 'sqlite').
 *
 * References: ADR-001, ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class SequenceNotSupportedException extends ConfigurationBase implements MappingException
{
    /** The entity class the failure concerns. */
    public private(set) string $class = '';

    /** The PDO driver, which has no sequences. */
    public private(set) string $driver = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::SequenceNotSupported, message: $message, previous: $previous);
    }

    public static function byDriver(string $class, string $driver): self
    {
        $failure = new self("{$class} takes its id from a sequence, and the {$driver} driver has no sequences.");
        $failure->class = $class;
        $failure->driver = $driver;

        return $failure;
    }
}

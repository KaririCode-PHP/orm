<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── MigrationVersionTakenException ───────────────────────────────────

/**
 * A migration version that another migration has: a generated one whose file
 * already exists, or two of those given to MigrationExecutor.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5297 (OrmCode::MigrationVersionTaken).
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
 * use KaririCode\ORM\Exception\MigrationVersionTakenException;
 * use Psr\Clock\ClockInterface;
 *
 * $clock = new class implements ClockInterface {
 *     public function now(): DateTimeImmutable
 *     {
 *         return new DateTimeImmutable('2026-12-06 10:00:00 UTC');
 *     }
 * };
 * $generator = new MigrationGenerator($clock);
 * $path = sys_get_temp_dir() . '/orm-taken-' . getmypid();
 * $file = $generator->blank('Add order notes', $path);
 *
 * try {
 *     $generator->blank('Add order totals', $path);   // the same instant
 * } catch (MigrationVersionTakenException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->version === '20261206_100000_000000');
 * unlink($file);
 * rmdir($path);
 * ```
 *
 * References: ADR-019, ADR-022, ADR-023; SPEC-001 §13.
 *
 * @api
 */
final class MigrationVersionTakenException extends RuntimeBase implements MigrationException
{
    /** The migration version. */
    public private(set) string $version = '';

    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::MigrationVersionTaken, message: $message, previous: $previous);
    }

    /** A migration file of that version already exists: generating again never overwrites it. */
    public static function forVersion(string $version): self
    {
        $failure = new self("Migration {$version} already exists; it is not overwritten.");
        $failure->version = $version;

        return $failure;
    }

    /** Two migrations have that version, and the history knows a migration by its version alone: none of them runs. */
    public static function sharedBy(string $version, string $first, string $second): self
    {
        $failure = new self("Migration {$version} is claimed by {$first} and by {$second}; give one of them another version.");
        $failure->version = $version;

        return $failure;
    }
}

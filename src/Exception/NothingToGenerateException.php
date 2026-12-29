<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── NothingToGenerateException ───────────────────────────────────────

/**
 * A migration generator that found no schema difference and no auditable
 * entity.
 *
 * Specification 4.8.1 §8.4: one final class per failure, one named
 * constructor per rule (ADR-022); it implements MigrationException, one
 * `catch` for its block.
 * Family Runtime; code 5296 (OrmCode::NothingToGenerate).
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
 * use KaririCode\ORM\Exception\NothingToGenerateException;
 * use KaririCode\ORM\Exception\OrmCode;
 *
 * try {
 *     (new MigrationGenerator())->generate([], sys_get_temp_dir());
 * } catch (NothingToGenerateException $refused) {
 * }
 * assert(isset($refused));
 * assert($refused->getCode() === OrmCode::NothingToGenerate->value);
 * ```
 *
 * References: ADR-019, ADR-022; SPEC-001 §13.
 *
 * @api
 */
final class NothingToGenerateException extends RuntimeBase implements MigrationException
{
    private function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(errorCode: OrmCode::NothingToGenerate, message: $message, previous: $previous);
    }

    public static function noDifferences(): self
    {
        return new self('No schema differences or auditable entities: nothing to generate.');
    }
}

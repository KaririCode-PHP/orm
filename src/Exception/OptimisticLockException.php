<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── OptimisticLockException ──────────────────────────────────────────

/**
 * Another writer changed the row since it was loaded (version mismatch).
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class OptimisticLockException extends \RuntimeException implements OrmException, Runtime
{
    /** The identifier is not echoed (E-047); reload the entity and retry. */
    public static function versionMismatch(string $entityClass, mixed $id, int $expectedVersion): self
    {
        return new self(
            "{$entityClass} was modified concurrently (expected version {$expectedVersion}). Reload and retry.",
            5235,
        );
    }
}

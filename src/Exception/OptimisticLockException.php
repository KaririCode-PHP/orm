<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Conflict;
use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── OptimisticLockException ──────────────────────────────────────────

/**
 * Another transaction changed the row after it was loaded: the UPDATE guarded
 * by #[Version] matched no row.
 *
 * Family Conflict, a subfamily of Runtime (ADR-021): an edge answers 409
 * (HTTP) or ABORTED (gRPC), and a queue retries with backoff. It keeps the
 * Runtime base until 6.0.0, so a catch of `Runtime` or of that base still
 * catches it. Code 5235.
 *
 * Preconditions: the message names the class and the expected version, not the
 * id; the flush has rolled back, so reload the entity and retry.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example: two sessions update the same versioned row; the second `flush()`
 * throws versionMismatch().
 *
 * References: ADR-011; ADR-021; Spec V4.3.3 §8.4; SPEC-001 §4.3;
 * KaririCode Specification ADR-001.
 *
 * @since 4.7.0
 *
 * @api
 */
final class OptimisticLockException extends RuntimeBase implements OrmException, Conflict
{
    /** The identifier is not echoed (E-047); reload the entity and retry. */
    public static function versionMismatch(string $entityClass, mixed $id, int $expectedVersion): self
    {
        return new self(OrmCode::VersionMismatch, "{$entityClass} was modified concurrently (expected version {$expectedVersion}). Reload and retry.");
    }
}

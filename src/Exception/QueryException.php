<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── QueryException ───────────────────────────────────────────────────

/**
 * A statement failed while executing.
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class QueryException extends \RuntimeException implements OrmException, Runtime
{
    /**
     * The driver message can contain row values (e.g. a duplicate key), so it is
     * kept only on the previous exception; the message carries the SQLSTATE.
     */
    public static function executionFailed(string $sql, string $sqlState, ?\Throwable $previous = null): self
    {
        return new self("Query execution failed [SQLSTATE {$sqlState}]: {$sql}", 5221, $previous);
    }
}

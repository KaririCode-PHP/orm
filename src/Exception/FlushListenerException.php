<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── FlushListenerException ───────────────────────────────────────────

/**
 * postFlush listeners failed after the data was committed (nothing was rolled back).
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class FlushListenerException extends \RuntimeException implements OrmException, Runtime
{
    public static function postFlushFailed(int $failures, \Throwable $first): self
    {
        return new self("{$failures} postFlush listener(s) failed after COMMIT.", 5321, $first);
    }
}

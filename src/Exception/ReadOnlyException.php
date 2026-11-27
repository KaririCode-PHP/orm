<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Runtime;

// ── ReadOnlyException ────────────────────────────────────────────────

/**
 * Code tried to persist or remove an entity declared #[Entity(readOnly: true)].
 *
 * Family: Contract\Exception\Runtime (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class ReadOnlyException extends \RuntimeException implements OrmException, Runtime
{
    public static function mutationNotAllowed(string $entityClass): self
    {
        return new self("Cannot persist or remove {$entityClass}: the entity is declared readOnly.", 5261);
    }
}

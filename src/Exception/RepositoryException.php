<?php

declare(strict_types=1);

namespace KaririCode\ORM\Exception;

use KaririCode\Contract\Exception\Configuration;

// ── RepositoryException ──────────────────────────────────────────────

/**
 * A repository could not be resolved for an entity class.
 *
 * Family: Contract\Exception\Configuration (Spec V4.3.3 §8.4). Codes in the
 * package range 5200–5399; messages never echo input values (E-047).
 *
 * @since 4.7.0
 */
final class RepositoryException extends \RuntimeException implements OrmException, Configuration
{
    public static function entityClassNotFound(string $class): self
    {
        return new self("Entity class {$class} does not exist.", 5311);
    }

    public static function invalidRepositoryClass(string $class): self
    {
        return new self("{$class} must extend AbstractRepository.", 5312);
    }
}

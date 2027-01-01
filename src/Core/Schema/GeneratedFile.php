<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Schema;

// ── GeneratedFile ────────────────────────────────────────────────────

/**
 * Writes one file that a generator made, and the directory it goes to. PHP
 * answers a failure with a warning, which a build that only reads the exit
 * code does not see, so the generator gets null and throws the exception of
 * its block.
 *
 * Preconditions: $name holds no directory.
 *
 * Thread-safety: stateless.
 *
 * Side effects: creates the directory and writes the file, in place of one
 * with its name.
 *
 * Example: `GeneratedFile::write('/app/src/Entity', 'Order.php', $code) ?? throw …`
 *
 * References: SPEC-001 §12.
 *
 * @internal
 */
final class GeneratedFile
{
    /** @return string|null the path of the file, null when it was not written whole */
    public static function write(string $directory, string $name, string $content): ?string
    {
        set_error_handler(static fn(): bool => true);

        try {
            if (!is_dir($directory) && !mkdir(directory: $directory, permissions: 0755, recursive: true) && !is_dir($directory)) {
                return null;
            }

            $path = rtrim($directory, '/') . '/' . $name;

            return file_put_contents($path, $content) === strlen($content) ? $path : null;
        } finally {
            restore_error_handler();
        }
    }
}

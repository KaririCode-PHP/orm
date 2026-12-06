<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Support;

// ── SourceFiles ──────────────────────────────────────────────────────

/** Lists the PHP files under a directory of the package, for the conformance scans. */
final class SourceFiles
{
    /** @return list<\SplFileInfo> */
    public static function php(string $directory): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $directory)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file;
            }
        }

        return $files;
    }

    /** @return list<string> the matches of a glob pattern under the package root, [] when there are none */
    public static function glob(string $pattern): array
    {
        $matches = glob(dirname(__DIR__, 2) . '/' . $pattern);

        return $matches === false ? [] : $matches;
    }
}

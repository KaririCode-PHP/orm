<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Conformance;

use KaririCode\ORM\Tests\Support\SourceFiles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Section markers are exactly 72 characters long, measured from "//"
 * without the indentation: the convention of the components already
 * reviewed (Router, Authorization, Parser, Authenticator). Renaming a class
 * changes the marker's length; this test catches it.
 */
final class SectionMarkerTest extends TestCase
{
    #[Test]
    public function markersHave72CharactersFromTheCommentStart(): void
    {
        $bad = [];
        foreach (['src', 'tests'] as $dir) {
            foreach (SourceFiles::php($dir) as $file) {
                $lines = file($file->getPathname());
                foreach ($lines === false ? [] : $lines as $n => $line) {
                    $marker = trim($line);
                    if (str_starts_with($marker, '// ──') && mb_strlen($marker) !== 72) {
                        $bad[] = $file->getFilename() . ':' . ($n + 1) . ' (' . mb_strlen($marker) . ')';
                    }
                }
            }
        }

        self::assertSame([], $bad);
    }
}

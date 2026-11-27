<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Conformance;

use PHPUnit\Framework\TestCase;

/**
 * Marcadores de secao com exatamente 72 caracteres medidos a partir de "//",
 * sem a indentacao: a convencao dos componentes ja revisados (Router,
 * Authorization, Parser, Authenticator). Renomear uma classe muda o
 * comprimento do marcador; este teste pega isso.
 */
final class SectionMarkerTest extends TestCase
{
    public function testMarkersHave72CharactersFromTheCommentStart(): void
    {
        $bad = [];
        foreach (['src', 'tests'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $dir));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $n => $line) {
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

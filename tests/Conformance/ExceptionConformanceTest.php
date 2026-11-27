<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Conformance;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\ORM\Exception\OrmException;
use PHPUnit\Framework\TestCase;

// ── ExceptionConformanceTest ─────────────────────────────────────────

/** Spec V4.3.3 §8.4 and the ecosystem error-code registry (ORM: 5200–5399). */
final class ExceptionConformanceTest extends TestCase
{
    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Runtime::class];

    public function testEveryExceptionIsFinalImplementsTheMarkerAndExactlyOneFamily(): void
    {
        foreach ($this->exceptionClasses() as $class) {
            $ref      = new \ReflectionClass($class);
            $families = array_values(array_filter(self::FAMILIES, static fn(string $f): bool => $ref->implementsInterface($f)));

            self::assertTrue($ref->isFinal(), "{$class} must be final");
            self::assertTrue($ref->implementsInterface(OrmException::class), "{$class} must implement OrmException");
            self::assertCount(1, $families, "{$class} must implement exactly one contract family");

            $depth = 0;
            for ($parent = $ref->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                ++$depth;
            }
            self::assertLessThanOrEqual(2, $depth, "{$class}: inheritance depth must be <= 2");
        }
    }

    public function testCodesAreUniqueAndInsideThePackageRange(): void
    {
        $codes = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Exception/*.php') ?: [] as $file) {
            preg_match_all('/new self\([^;]*?,\s*(\d{4})\s*[,)]/s', (string) file_get_contents($file), $m);
            array_push($codes, ...array_map('intval', $m[1]));
        }

        self::assertNotEmpty($codes);
        self::assertSame($codes, array_values(array_unique($codes)), 'codes must be unique');
        foreach ($codes as $code) {
            self::assertTrue($code >= 5200 && $code <= 5399, "code {$code} outside 5200–5399");
        }
    }

    public function testNoExceptionIsThrownOutsideNamedFactories(): void
    {
        $offenders = [];
        $files     = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && !str_contains($file->getPathname(), '/src/Exception/')
                && str_contains((string) file_get_contents($file->getPathname()), 'throw new ')) {
                $offenders[] = $file->getFilename();
            }
        }

        self::assertSame([], $offenders);
    }

    /** @return list<class-string> */
    private function exceptionClasses(): array
    {
        $classes = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Exception/*.php') ?: [] as $file) {
            $class = 'KaririCode\\ORM\\Exception\\' . basename($file, '.php');
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}

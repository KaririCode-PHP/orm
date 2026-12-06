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
use KaririCode\ORM\Tests\Support\SourceFiles;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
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
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $codes  = [];
        foreach (SourceFiles::glob('src/Exception/*.php') as $file) {
            foreach ((new NodeFinder())->findInstanceOf($parser->parse((string) file_get_contents($file)) ?? [], Node\Expr\New_::class) as $new) {
                if (!$new->class instanceof Node\Name || $new->class->toLowerString() !== 'self') {
                    continue;
                }
                $code = self::codeArgument($new);
                self::assertNotNull($code, basename($file) . ':' . $new->getStartLine() . ' passes no literal code');
                $codes[] = $code;
            }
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
        foreach (SourceFiles::php('src') as $file) {
            if (!str_contains($file->getPathname(), '/src/Exception/')
                && str_contains((string) file_get_contents($file->getPathname()), 'throw new ')) {
                $offenders[] = $file->getFilename();
            }
        }

        self::assertSame([], $offenders);
    }

    /** The literal code a `new self(...)` passes, by name or as its second argument. */
    private static function codeArgument(Node\Expr\New_ $new): ?int
    {
        $args   = $new->getArgs();
        $byName = array_values(array_filter($args, static fn(Node\Arg $arg): bool => $arg->name?->toString() === 'code'));
        $arg    = $byName[0] ?? (isset($args[1]) && $args[1]->name === null ? $args[1] : null);

        return $arg?->value instanceof Node\Scalar\Int_ ? $arg->value->value : null;
    }

    /** @return list<class-string> */
    private function exceptionClasses(): array
    {
        $classes = [];
        foreach (SourceFiles::glob('src/Exception/*.php') as $file) {
            $class = 'KaririCode\\ORM\\Exception\\' . basename($file, '.php');
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}

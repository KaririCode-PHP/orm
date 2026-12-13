<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Conformance;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Conflict;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\Exception\ConfigurationException;
use KaririCode\Exception\ConflictException;
use KaririCode\Exception\ContainerException;
use KaririCode\Exception\NotFoundException;
use KaririCode\Exception\ProtocolException;
use KaririCode\Exception\RuntimeException;
use KaririCode\Exception\ValidationException;
use KaririCode\ORM\Exception\OptimisticLockException;
use KaririCode\ORM\Exception\OrmCode;
use KaririCode\ORM\Exception\OrmException;
use KaririCode\ORM\Tests\Support\SourceFiles;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

// ── ExceptionConformanceTest ─────────────────────────────────────────

/**
 * Spec V4.3.3 §8.4 through kariricode/exception (ADR-019): every exception
 * extends the base of its one contract family, and every factory passes an
 * OrmCode case of its own.
 */
final class ExceptionConformanceTest extends TestCase
{
    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Runtime::class];

    /** The kariricode/exception base of each family the ORM throws. */
    private const array BASES = [
        Validation::class    => ValidationException::class,
        NotFound::class      => NotFoundException::class,
        Configuration::class => ConfigurationException::class,
        ContainerFailure::class => ContainerException::class,
        Protocol::class      => ProtocolException::class,
        Runtime::class       => RuntimeException::class,
    ];

    /** The Runtime subfamilies of kariricode/contract 2.14 the ORM throws, and their bases (ADR-021). */
    private const array RUNTIME_SUBFAMILY_BASES = [
        Conflict::class => ConflictException::class,
    ];

    public function testEveryExceptionIsFinalAndExtendsTheBaseOfItsOneFamily(): void
    {
        foreach ($this->exceptionClasses() as $class) {
            $ref      = new \ReflectionClass($class);
            $families = array_values(array_filter(self::FAMILIES, static fn(string $f): bool => $ref->implementsInterface($f)));

            self::assertTrue($ref->isFinal(), "{$class} must be final");
            self::assertTrue($ref->implementsInterface(OrmException::class), "{$class} must implement OrmException");
            self::assertCount(1, $families, "{$class} must implement exactly one contract family");
            $subfamilies = array_values(array_filter(array_keys(self::RUNTIME_SUBFAMILY_BASES), static fn(string $f): bool => $ref->implementsInterface($f)));
            $base        = $subfamilies === [] ? self::BASES[$families[0]] : self::RUNTIME_SUBFAMILY_BASES[$subfamilies[0]];
            self::assertSame($base, $ref->getParentClass() !== false ? $ref->getParentClass()->getName() : null, "{$class} extends the kariricode/exception base of its family");
        }
    }

    /** ADR-021: an optimistic-lock failure is the Conflict of the error model, still a Runtime failure. */
    public function testAnOptimisticLockFailureIsAConflict(): void
    {
        $lock = new \ReflectionClass(OptimisticLockException::class);

        self::assertTrue($lock->implementsInterface(Conflict::class));
        self::assertTrue($lock->implementsInterface(Runtime::class), 'every catch (Runtime) still catches it');
        self::assertSame(5235, OptimisticLockException::versionMismatch('App\\Order', 42, 3)->getCode());
    }

    public function testEveryFactoryPassesItsOwnOrmCode(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $used   = [];
        foreach (SourceFiles::glob('src/Exception/*.php') as $file) {
            foreach ((new NodeFinder())->findInstanceOf($parser->parse((string) file_get_contents($file)) ?? [], Node\Expr\New_::class) as $new) {
                if (!$new->class instanceof Node\Name || $new->class->toLowerString() !== 'self') {
                    continue;
                }
                $case = self::caseArgument($new);
                self::assertNotNull($case, basename($file) . ':' . $new->getStartLine() . ' passes no OrmCode case');
                $used[] = $case;
            }
        }

        sort($used);
        $cases = array_map(static fn(OrmCode $case): string => $case->name, OrmCode::cases());
        sort($cases);
        self::assertSame($cases, $used, 'each case is passed by exactly one factory');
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

    /** The OrmCode case a `new self(...)` passes, by name or as its first argument. */
    private static function caseArgument(Node\Expr\New_ $new): ?string
    {
        $args   = $new->getArgs();
        $byName = array_values(array_filter($args, static fn(Node\Arg $arg): bool => $arg->name?->toString() === 'errorCode'));
        $arg    = $byName[0] ?? (isset($args[0]) && $args[0]->name === null ? $args[0] : null);
        $value  = $arg?->value;

        return $value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->class->toString() === 'OrmCode' && $value->name instanceof Node\Identifier
            ? $value->name->toString()
            : null;
    }

    /** @return list<class-string> */
    private function exceptionClasses(): array
    {
        $classes = [];
        foreach (SourceFiles::glob('src/Exception/*.php') as $file) {
            $class = 'KaririCode\\ORM\\Exception\\' . basename($file, '.php');
            if (class_exists($class) && is_a(object_or_class: $class, class: \Throwable::class, allow_string: true)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}

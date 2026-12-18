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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ExceptionConformanceTest ─────────────────────────────────────────

/**
 * Spec V4.3.3 §8.4 through kariricode/exception (ADR-019): every exception
 * extends the base of its one contract family, and every factory passes an
 * OrmCode case of its own.
 */
final class ExceptionConformanceTest extends TestCase
{
    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Conflict::class, Runtime::class];

    /** The kariricode/exception base of each family the ORM throws. */
    private const array BASES = [
        Validation::class    => ValidationException::class,
        NotFound::class      => NotFoundException::class,
        Configuration::class => ConfigurationException::class,
        ContainerFailure::class => ContainerException::class,
        Conflict::class      => ConflictException::class,
        Protocol::class      => ProtocolException::class,
        Runtime::class       => RuntimeException::class,
    ];

    #[Test]
    public function everyExceptionIsFinalAndExtendsTheBaseOfItsOneFamily(): void
    {
        foreach ($this->exceptionClasses() as $class) {
            $ref      = new \ReflectionClass($class);
            $families = array_values(array_filter(self::FAMILIES, static fn(string $f): bool => $ref->implementsInterface($f)));
            // A subfamily (Conflict under Runtime) is the family: the edge reads it first.
            $families = array_values(array_filter($families, static fn(string $f): bool => [] === array_filter($families, static fn(string $g): bool => $g !== $f && is_subclass_of($g, $f))));

            self::assertTrue($ref->isFinal(), "{$class} must be final");
            self::assertTrue($ref->implementsInterface(OrmException::class), "{$class} must implement OrmException");
            self::assertCount(1, $families, "{$class} must implement exactly one contract family");
            self::assertSame(self::BASES[$families[0]], $ref->getParentClass() !== false ? $ref->getParentClass()->getName() : null, "{$class} extends the kariricode/exception base of its family");
        }
    }

    /** ADR-021: an optimistic-lock failure is the Conflict of the error model, on its base since 7.0.0. */
    #[Test]
    public function anOptimisticLockFailureIsAConflict(): void
    {
        $lock = new \ReflectionClass(OptimisticLockException::class);

        self::assertTrue($lock->implementsInterface(Conflict::class));
        self::assertTrue($lock->implementsInterface(Runtime::class), 'every catch (Runtime) still catches it');
        self::assertTrue($lock->isSubclassOf(ConflictException::class), 'the base of its family (ADR-021, ADR-022)');
        self::assertSame(5235, OptimisticLockException::versionMismatch('App\\Order', 42, 3)->getCode());
    }

    /** Specification 4.8.1 §8.4 (E-074): each class fixes its OrmCode case in its private constructor, and each case has one class. */
    #[Test]
    public function eachClassFixesItsOwnOrmCode(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $used   = [];

        foreach (SourceFiles::glob('src/Exception/*.php') as $file) {
            $tree = $parser->parse((string) file_get_contents($file)) ?? [];
            if ([] === (new NodeFinder())->findInstanceOf($tree, Node\Stmt\Class_::class)) {
                continue; // an interface or the enum
            }

            $calls = array_values(array_filter(
                (new NodeFinder())->findInstanceOf($tree, Node\Expr\StaticCall::class),
                static fn(Node\Expr\StaticCall $call): bool => $call->class instanceof Node\Name && $call->class->toLowerString() === 'parent',
            ));
            self::assertCount(1, $calls, basename($file) . ': one parent constructor call');
            $case = self::caseArgument($calls[0]);
            self::assertNotNull($case, basename($file) . ' fixes no OrmCode case');
            $used[] = $case;

            foreach ((new NodeFinder())->findInstanceOf($tree, Node\Expr\New_::class) as $new) {
                if ($new->class instanceof Node\Name && $new->class->toLowerString() === 'self') {
                    self::assertNull(self::caseArgument($new), basename($file) . ':' . $new->getStartLine() . ' passes a code to its own constructor');
                }
            }
        }

        sort($used);
        $cases = array_map(static fn(OrmCode $case): string => $case->name, OrmCode::cases());
        sort($cases);
        self::assertSame($cases, $used, 'each case is fixed by exactly one class');
    }

    #[Test]
    public function noExceptionIsThrownOutsideNamedFactories(): void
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

    /** The OrmCode case a call passes, by name or as its first argument. */
    private static function caseArgument(Node\Expr\New_|Node\Expr\StaticCall $new): ?string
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

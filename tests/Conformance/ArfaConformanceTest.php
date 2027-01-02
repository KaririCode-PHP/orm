<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Conformance;

use KaririCode\ORM\Core\Hydration\TypeConverter\TypeConverter;
use KaririCode\ORM\Tests\Support\SourceFiles;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ArfaConformanceTest ──────────────────────────────────────────────

/**
 * What the source tree itself shows of ARFA 1.3 at level 1 and of Spec
 * V4.11.0, so a violation fails CI instead of depending on review: the suite
 * the other components run, adapted to the ORM. What only a run can show has
 * its tests elsewhere (SPEC-001 §17). Exceptions have their own suite
 * (ExceptionConformanceTest) and section markers theirs (SectionMarkerTest).
 * Errata IDs follow the canonical numbering; section numbers refer to
 * Spec V4.11.0.
 */
final class ArfaConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    private const string NAMESPACE_PREFIX = 'KaririCode\\ORM\\';

    /** Backed enums whose values cross a boundary (§10): RelationLoadMode names the strings #[Relation(fetch:)] takes. */
    /** RelationLoadMode is written in #[Relation(fetch)]; OrmCode's value is getCode() and the message prefix. */
    private const array BACKED_ENUMS = ['src/Core/Relation/RelationLoadMode.php', 'src/Exception/OrmCode.php'];

    /** The packages that the source may name: the contracts, the exception bases and the PSR ports (ADR-020). */
    private const array PORTS = ['KaririCode\\Contract', 'KaririCode\\Exception', 'KaririCode\\ORM', 'Psr\\Clock', 'Psr\\Log', 'Psr\\SimpleCache'];

    /** What PHP hands to a request or to a terminal without an argument. */
    private const string TRANSPORT_STATE = '/\$_(?:COOKIE|ENV|FILES|GET|POST|REQUEST|SERVER|SESSION)\b|\bPHP_SAPI\b|\bSTD(?:ERR|IN|OUT)\b|\bphp:\/\/|\b(?:header|http_response_code|php_sapi_name|setcookie)\s*\(/';

    /** The markers of comment criteria C2–C5 (§17); C1 is the summary that opens the docblock. */
    private const array COMMENT_MARKERS = ['Preconditions:', 'Thread-safety:', 'Side effects:', 'Example', 'References:'];

    private const string CLASS_DECLARATION = '/^\s*((?:(?:final|abstract|readonly)\s+)*)(class|interface|trait|enum)\s+(\w+)/m';

    // ── Spec V4.0 errata ─────────────────────────────────────────────────

    #[Test]
    public function noJsonSerialize(): void
    {
        self::assertSame([], $this->filesMatching('src', '/function\s+jsonSerialize\s*\(/'), 'E-001');
    }

    #[Test]
    public function noPropertyHooksOnReadonlyClasses(): void
    {
        $violations = [];
        foreach ($this->files('src') as $file) {
            $content = $this->read($file);
            if (str_contains($content, 'readonly class') && preg_match('/\{\s*(?:get|set)\s*(?:=>|\{)/', $content) === 1) {
                $violations[] = $this->relative($file);
            }
        }

        self::assertSame([], $violations, 'E-002, E-040');
    }

    #[Test]
    public function enumsArePureUnlessTheirValueCrossesABoundary(): void
    {
        self::assertSame(self::BACKED_ENUMS, $this->filesMatching('src', '/^\s*enum\s+\w+\s*:\s*\w+/m'), 'E-003, §10');
    }

    #[Test]
    public function noToArrayOrFromArray(): void
    {
        self::assertSame([], $this->filesMatching('src', '/function\s+(?:toArray|fromArray)\s*\(/'), 'E-004');
    }

    #[Test]
    public function docblocksHaveNoTautologicalOpeners(): void
    {
        self::assertSame(
            [],
            $this->filesMatching('src', '/\*\s+(?:Gets the|Sets the|Returns the|Represents an?|Executes the)\b/'),
            'E-005',
        );
    }

    #[Test]
    public function concreteClassesAreFinal(): void
    {
        $violations = [];
        foreach ($this->files('src') as $file) {
            preg_match_all(self::CLASS_DECLARATION, $this->read($file), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if ($match[2] === 'class' && !str_contains($match[1], 'final') && !str_contains($match[1], 'abstract')) {
                    $violations[] = $this->relative($file);
                }
            }
        }

        self::assertSame([], $violations, '§5.4');
    }

    #[Test]
    public function composerDeclaresConformanceLevelOne(): void
    {
        $declared = self::path($this->composer(), 'extra', 'kariricode');

        self::assertSame(['version' => '1.3', 'level' => 1], self::path($declared, 'arfa'), 'E-009, §29 G4');
        self::assertSame('5.0', self::path($declared, 'asvs', 'version'));
        self::assertContains(self::path($declared, 'asvs', 'level'), [1, 2, 3], '§29 G4');
        self::assertSame('4.11.0', self::path($declared, 'spec'), 'E-044');
    }

    // ── ARFA 1.3 principles ──────────────────────────────────────────────

    /** P1: a snapshot and a change set hold what toDb() gives, so what is done to an entity later cannot reach them. */
    #[Test]
    public function aConverterGivesTheDatabaseAScalar(): void
    {
        $converters = array_filter(
            array_map($this->className(...), $this->files('src/Core/Hydration/TypeConverter')),
            static fn(string $class): bool => is_subclass_of($class, TypeConverter::class),
        );

        self::assertNotSame([], $converters);
        foreach ($converters as $converter) {
            self::assertContains((string) (new \ReflectionMethod($converter, 'toDb'))->getReturnType(), ['?bool', '?float', '?int', '?string'], $converter);
        }
    }

    /** P4: HTTP, a queue or a terminal reaches the ORM through an adapter; the one in this package is the console's. */
    #[Test]
    public function onlyTheConsoleCommandsKnowATransport(): void
    {
        $others = [];
        foreach ($this->files('src') as $file) {
            preg_match_all('/\b(?:KaririCode|Psr)\\\\\w+(?=\\\\)/', $this->read($file), $named);
            foreach (array_diff($named[0], self::PORTS) as $package) {
                $others[$package][$this->relative($file)] = true;
            }
        }
        $commands = array_map($this->relative(...), $this->files('src/Integration/Console'));

        self::assertSame(['KaririCode\Console'], array_keys($others));
        self::assertSame($commands, array_keys($others['KaririCode\Console']));
        self::assertSame([], $this->filesMatching('src', self::TRANSPORT_STATE), 'what a request brings comes as an argument');
    }

    // ── Code Quality Directive ───────────────────────────────────────────

    /** tests/bootstrap.php is a script, not a class file. */
    #[Test]
    public function oneClassLikePerFile(): void
    {
        $violations = [];
        foreach ([...$this->files('src'), ...$this->files('tests')] as $file) {
            if ($this->relative($file) !== 'tests/bootstrap.php' && preg_match_all(self::CLASS_DECLARATION, $this->read($file)) !== 1) {
                $violations[] = $this->relative($file);
            }
        }

        self::assertSame([], $violations);
    }

    #[Test]
    public function strictTypesEverywhere(): void
    {
        $violations = [];
        foreach ([...$this->files('src'), ...$this->files('tests')] as $file) {
            if (!str_contains($this->read($file), 'declare(strict_types=1);')) {
                $violations[] = $this->relative($file);
            }
        }

        self::assertSame([], $violations);
    }

    #[Test]
    public function noInterfaceSuffixOrVagueNames(): void
    {
        $violations = [];
        foreach ($this->files('src') as $file) {
            preg_match_all(self::CLASS_DECLARATION, $this->read($file), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if (preg_match('/(?:Interface|Manager|Helper|Utils?)$/', $match[3]) === 1) {
                    $violations[] = $match[3];
                }
            }
        }

        self::assertSame([], $violations, '§16');
    }

    #[Test]
    public function noMagicPropertyAccessors(): void
    {
        self::assertSame([], $this->filesMatching('src', '/function\s+__(?:get|set|isset|unset|call|callStatic)\s*\(/'));
    }

    /** A method a PHP interface declares (IteratorAggregate::getIterator()) keeps its name. */
    #[Test]
    public function publicAccessorsTakeArguments(): void
    {
        $violations = [];
        foreach ($this->files('src') as $file) {
            $class = $this->className($file);
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() === $class
                    && $method->getNumberOfParameters() === 0
                    && preg_match('/^(?:get|set)[A-Z]/', $method->getName()) === 1
                    && !self::declaredByPhp($method)) {
                    $violations[] = "{$class}::{$method->getName()}";
                }
            }
        }

        self::assertSame([], $violations, '§18');
    }

    // ── Structure ────────────────────────────────────────────────────────

    #[Test]
    public function contractsAreInterfaces(): void
    {
        foreach ($this->files('src/Contract') as $file) {
            self::assertTrue(interface_exists($this->className($file)), $this->relative($file));
        }
    }

    #[Test]
    public function noMutableStaticState(): void
    {
        foreach ($this->files('src') as $file) {
            self::assertDoesNotMatchRegularExpression('/^\s*(?:(?:public|protected|private)\s+)?static\s+(?!function\b|fn\b)[\w?\\\\|]*\s*\$/m', $this->read($file), '§12: ' . $this->relative($file));
        }
    }

    #[Test]
    public function noDuckTyping(): void
    {
        foreach ($this->files('src') as $file) {
            $source = $this->read($file);
            self::assertStringNotContainsString('method_exists(', $source, '§31: ' . $this->relative($file));
            self::assertDoesNotMatchRegularExpression('/is_callable\(\s*\[/', $source, '§31: ' . $this->relative($file));
        }
    }

    #[Test]
    public function inheritanceStaysShallow(): void
    {
        foreach ($this->files('src') as $file) {
            $depth = 1;
            for ($parent = (new \ReflectionClass($this->className($file)))->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                if (str_starts_with($parent->getName(), self::NAMESPACE_PREFIX)) {
                    ++$depth;
                }
            }

            self::assertLessThanOrEqual(2, $depth, '§29.2: ' . $this->relative($file));
        }
    }

    #[Test]
    public function rootQualityConfigurationIsPresentAndTheLockIsCommitted(): void
    {
        foreach (['phpstan.neon', 'psalm.xml', 'phpunit.xml.dist', '.php-cs-fixer.dist.php', 'infection.json5', 'devkit.php', 'composer.lock'] as $config) {
            self::assertFileExists(self::ROOT . '/' . $config, '§31');
        }
        self::assertStringNotContainsString('composer.lock', (string) @file_get_contents(self::ROOT . '/.gitignore'), '§32');
    }

    #[Test]
    public function kaririCodeDevkitInstallsThePinnedToolchain(): void
    {
        $devkit = require self::ROOT . '/devkit.php';
        self::assertIsArray($devkit);
        self::assertTrue($devkit['root_configs'] ?? false, 'kcode runs the configs committed at the root (§31, ADR-017)');

        $tools = $devkit['tools'] ?? null;
        self::assertIsArray($tools);
        foreach (['phpunit', 'phpstan', 'psalm', 'php-cs-fixer', 'infection/infection'] as $tool) {
            self::assertArrayHasKey($tool, $tools);
            self::assertIsString($tools[$tool]);
            self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/', $tools[$tool], "§32: {$tool} is pinned to one version");
        }

        self::assertArrayNotHasKey('tomasvotruba/cognitive-complexity', $tools);
        self::assertStringNotContainsString('"tomasvotruba/cognitive-complexity"', $this->read(self::ROOT . '/devkit.lock'));
        self::assertStringContainsString('.kcode/cognitive/extension.neon', $this->read(self::ROOT . '/phpstan.neon'));
        self::assertFileExists(self::ROOT . '/.kcode/cognitive/extension.neon');

        self::assertNull(self::path($this->composer(), 'require-dev'), 'the tools come from devkit.php, not require-dev (ADR-017)');
    }

    #[Test]
    public function composerRequiresTheContractPackage(): void
    {
        self::assertIsString(self::path($this->composer(), 'require', 'kariricode/contract'));
    }

    #[Test]
    public function requiredDirectoriesExist(): void
    {
        foreach (['src/Contract', 'src/Attribute', 'src/Core/Mapping', 'src/Core/UnitOfWork', 'src/Core/Repository', 'src/Core/Connection', 'src/Exception', 'docs/adr', 'docs/spec', 'docs/quality'] as $directory) {
            self::assertDirectoryExists(self::ROOT . '/' . $directory);
        }
    }

    /** The ADRs, specs and quality documents that README, docs/ and src/ cite exist; the retired ADR-ORM-NNN numbering is gone. */
    #[Test]
    public function documentationReferencesResolve(): void
    {
        $documents = [self::ROOT . '/README.md', ...SourceFiles::glob('docs/*/*.md'), ...$this->files('src')];
        $missing   = [];
        foreach ($documents as $document) {
            $text = $this->read($document);
            preg_match_all('#\b(docs/(?:adr|spec|quality)/[A-Za-z0-9._-]+\.md)#', $text, $paths);
            foreach ($paths[1] as $path) {
                if (!is_file(self::ROOT . '/' . $path)) {
                    $missing[] = $this->relative($document) . ' → ' . $path;
                }
            }
            preg_match_all('/\bADR-(\d{3})\b/', $text, $adrs);
            foreach (array_unique($adrs[1]) as $number) {
                if (SourceFiles::glob("docs/adr/ADR-{$number}-*.md") === []) {
                    $missing[] = $this->relative($document) . " → ADR-{$number}";
                }
            }
            if (str_contains($text, 'ADR-ORM-')) {
                $missing[] = $this->relative($document) . ' → ADR-ORM-…';
            }
        }

        self::assertSame([], $missing);
    }

    // ── Spec V4.11.0 §17 and §30 ─────────────────────────────────────────

    #[Test]
    public function docblocksMeetTheFiveCommentCriteria(): void
    {
        foreach ($this->files('src') as $file) {
            $doc     = (string) (new \ReflectionClass($this->className($file)))->getDocComment();
            $summary = trim((string) preg_replace('#^/\*\*\s*\*\s*#', '', $doc));

            self::assertNotSame('', $doc, $this->relative($file) . ': C1 domain role');
            self::assertDoesNotMatchRegularExpression('/^(Represents|This (class|interface|enum|trait)|Class|Interface)\b/', $summary, $this->relative($file) . ': C1 states a role');

            foreach (self::COMMENT_MARKERS as $marker) {
                self::assertStringContainsString($marker, $doc, $this->relative($file));
            }
        }
    }

    #[Test]
    public function callsWithThreeOrMoreArgumentsNameThem(): void
    {
        $parser    = (new ParserFactory())->createForNewestSupportedVersion();
        $finder    = new NodeFinder();
        $offenders = [];
        $checked   = 0;

        foreach ($this->files('src') as $file) {
            foreach ($finder->findInstanceOf($parser->parse($this->read($file)) ?? [], Node\Expr\CallLike::class) as $call) {
                if ($call->isFirstClassCallable() || count($call->getArgs()) < 3 || self::isFormatCall($call)) {
                    continue;
                }

                ++$checked;
                foreach ($call->getArgs() as $argument) {
                    if ($argument->name === null && !$argument->unpack) {
                        $offenders[] = $this->relative($file) . ':' . $call->getStartLine();

                        break;
                    }
                }
            }
        }

        self::assertGreaterThan(0, $checked);
        self::assertSame([], $offenders, '§30: name the arguments of every call with three or more');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** sprintf() and its kin take a format and its values: naming them adds nothing, and dynamic calls cannot be named. */
    private static function isFormatCall(Node\Expr\CallLike $call): bool
    {
        return $call instanceof Node\Expr\FuncCall
            && (!$call->name instanceof Node\Name || in_array(needle: $call->name->toLowerString(), haystack: ['sprintf', 'printf', 'vsprintf'], strict: true));
    }

    private static function declaredByPhp(\ReflectionMethod $method): bool
    {
        try {
            return $method->getPrototype()->getDeclaringClass()->isInternal();
        } catch (\ReflectionException) {
            return false;
        }
    }

    /** @return list<string> */
    private function files(string $directory): array
    {
        $files = array_map(static fn(\SplFileInfo $file): string => $file->getPathname(), SourceFiles::php($directory));
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function filesMatching(string $directory, string $pattern): array
    {
        return array_values(array_map(
            $this->relative(...),
            array_filter($this->files($directory), fn(string $file): bool => preg_match($pattern, $this->read($file)) === 1),
        ));
    }

    private function read(string $path): string
    {
        $content = file_get_contents($path);

        return $content !== false ? $content : self::fail("Cannot read {$path}");
    }

    private function relative(string $path): string
    {
        $root = (string) realpath(self::ROOT);

        return ltrim(str_starts_with($path, $root) ? substr($path, strlen($root)) : substr($path, strlen(self::ROOT)), '/');
    }

    /** @return class-string */
    private function className(string $file): string
    {
        $class = self::NAMESPACE_PREFIX . str_replace('/', '\\', substr($this->relative($file), strlen('src/'), -strlen('.php')));

        return class_exists($class) || interface_exists($class) ? $class : self::fail("Not autoloadable: {$class}");
    }

    private function composer(): mixed
    {
        return json_decode($this->read(self::ROOT . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function path(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}

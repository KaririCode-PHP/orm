<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Console;

use KaririCode\Console\Core\Application;
use KaririCode\Console\Core\Input\ArrayInput;
use KaririCode\Console\Core\Output\BufferedOutput;
use KaririCode\Console\Enum\ExitCode;
use KaririCode\Console\Provider\ConsoleServiceProvider;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationDirectory;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use KaririCode\ORM\Exception\MigrationApplyFailedException;
use KaririCode\ORM\Integration\Console\MakeMigrationCommand;
use KaririCode\ORM\Integration\Console\MigrateCommand;
use KaririCode\ORM\Integration\Console\MigrationStatusCommand;
use KaririCode\ORM\Integration\Console\RollbackMigrationCommand;
use KaririCode\ORM\Provider\MigrationServiceProvider;
use KaririCode\ORM\Tests\Support\ArrayContainer;
use KaririCode\ORM\Tests\Support\Databases;
use KaririCode\ORM\Tests\Support\FrozenClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrateCommand::class)]
#[CoversClass(RollbackMigrationCommand::class)]
#[CoversClass(MigrationStatusCommand::class)]
#[CoversClass(MakeMigrationCommand::class)]
#[CoversClass(MigrationServiceProvider::class)]
final class MigrationCommandsTest extends TestCase
{
    private string $path;

    private string $namespace;

    private DatabaseConnection $connection;

    private Application $console;

    protected function setUp(): void
    {
        $this->path       = sys_get_temp_dir() . '/orm-console-' . bin2hex(random_bytes(6));
        $this->connection = Databases::sqlite();
        $this->namespace  = 'App\\Migration\\Console' . bin2hex(random_bytes(4));
        $container        = new ArrayContainer();
        $container->instance(DatabaseConnection::class, $this->connection);
        (new MigrationServiceProvider(directory: $this->path, namespace: $this->namespace))->register($container);

        $this->console = ConsoleServiceProvider::buildApplication();
        foreach ([MigrateCommand::class, RollbackMigrationCommand::class, MigrationStatusCommand::class, MakeMigrationCommand::class] as $command) {
            $resolved = $container->get($command);
            self::assertInstanceOf($command, $resolved);
            $this->console->add($resolved);
        }

        $file = (new MigrationGenerator(new FrozenClock('2026-01-01 00:00:00.000000')))->blank(description: 'Create the notes table', directory: $this->path, namespace: $this->namespace);
        file_put_contents($file, str_replace(
            ["// \$connection->execute('CREATE TABLE ...');", "// \$connection->execute('DROP TABLE ...');"],
            ["\$connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY)');", "\$connection->execute('DROP TABLE notes');"],
            (string) file_get_contents($file),
        ));
    }

    protected function tearDown(): void
    {
        $files = glob($this->path . '/*.php');
        array_map(unlink(...), $files === false ? [] : $files);
        rmdir($this->path);
    }

    #[Test]
    public function aDryRunDoesNotEvenCreateTheMigrationLog(): void
    {
        $output = new BufferedOutput(decorated: false);
        $result = $this->console->run('migrate', new ArrayInput(options: ['dry-run' => true]), $output);
        self::assertSame(ExitCode::Success, $result->exitCode);
        self::assertStringContainsString('pending  20260101_000000_000000', $output->fetch());
        self::assertSame([], $this->connection->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"));
    }

    /** A role that may only read can ask what is pending. */
    #[Test]
    public function theStatusOfANewDatabaseCreatesNothing(): void
    {
        self::assertSame(['  pending  20260101_000000_000000  Create the notes table'], $this->dispatch('migrate:status'));
        self::assertSame([], $this->connection->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"));
    }

    #[Group('fail-closed')]
    #[Test]
    public function twoFilesOfOneVersionAreRefusedByEachCommand(): void
    {
        $file = $this->path . '/Migration_20260101_000000_000000.php';
        file_put_contents($this->path . '/NotesAgain.php', str_replace('class Migration_20260101_000000_000000', 'class NotesAgain', (string) file_get_contents($file)));

        foreach (['migrate', 'migrate:status', 'migrate:rollback'] as $command) {
            self::assertMatchesRegularExpression('/20260101_000000_000000 is claimed by \S+\\\\Migration_20260101_000000_000000 and by \S+\\\\NotesAgain;/', $this->failure($command));
        }
        self::assertSame([], $this->connection->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"));
    }

    #[Test]
    public function migratesReportsAndRollsBackTheMigrationsOfTheDirectory(): void
    {
        self::assertSame(["  pending  20260101_000000_000000  Create the notes table"], $this->dispatch('migrate:status'));
        self::assertSame(['  applied  20260101_000000_000000'], $this->dispatch('migrate'));
        self::assertCount(1, $this->connection->fetchAll("SELECT name FROM sqlite_master WHERE name = 'notes'"));
        self::assertSame(['Nothing to migrate.'], $this->dispatch('migrate'));
        self::assertSame(['  reverted  20260101_000000_000000'], $this->dispatch('migrate:rollback'));
        self::assertSame([], $this->connection->fetchAll("SELECT name FROM sqlite_master WHERE name = 'notes'"));
        self::assertSame(['Nothing to roll back.'], $this->dispatch('migrate:rollback'));
    }

    #[Test]
    public function makeMigrationWritesAFileThatMigrateApplies(): void
    {
        $created = $this->dispatch('make:migration', ['description' => 'Add the email index']);

        self::assertCount(1, $created);
        self::assertStringStartsWith('  created  ' . $this->path . '/Migration_', $created[0]);
        self::assertCount(2, $this->dispatch('migrate'));
        self::assertSame(ExitCode::Failure, $this->console->run('make:migration', new ArrayInput(['description' => ' ']), new BufferedOutput())->exitCode);
    }

    /** ARFA 1.3, P4: a command is one way to ask for a run, and what the run does and refuses does not depend on it (SPEC-001 §17). */
    #[Test]
    public function theExecutorDoesTheSameWithoutAConsole(): void
    {
        $this->dispatch('make:migration', ['description' => 'Add the email index']);
        $known    = (new MigrationDirectory($this->path, $this->namespace))->migrations();
        $direct   = Databases::sqlite();
        $executor = new MigrationExecutor($direct, new MigrationRepository($direct));
        $runs     = [
            'migrate:status'   => static fn(): array => array_map(static fn(Migration $migration): string => $migration->version(), $executor->dryRun($known)),
            'migrate'          => static fn(): array => $executor->migrate($known),
            'migrate:rollback' => static fn(): array => (array) $executor->rollback($known),
        ];

        foreach (['migrate:status', 'migrate', 'migrate:status', 'migrate', 'migrate:rollback', 'migrate:rollback', 'migrate:rollback', 'migrate:status'] as $command) {
            self::assertSame($runs[$command](), self::versionsIn($this->dispatch($command)), $command);
            self::assertSame(self::contentOf($direct), self::contentOf($this->connection), $command);
        }

        $this->connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        $direct->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        try {
            $executor->migrate($known);
            self::fail('up() creates a table that is there');
        } catch (MigrationApplyFailedException $failure) {
            self::assertStringContainsString($failure->getMessage(), $this->failure('migrate'));
        }
        self::assertSame(self::contentOf($direct), self::contentOf($this->connection));
    }

    #[Test]
    public function aFailureIsToldWithAnExitCodeOfItsOwn(): void
    {
        $this->connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        self::assertStringContainsString('20260101_000000_000000', $this->failure('migrate'), 'up() creates a table that is there');

        $this->connection->execute('DROP TABLE notes');
        $this->dispatch('migrate');
        $this->connection->execute('DROP TABLE notes');
        self::assertStringContainsString('20260101_000000_000000', $this->failure('migrate:rollback'), 'down() drops a table that is gone');

        self::assertSame(['Nothing to migrate.'], $this->dispatch('migrate:status'));
        $this->connection->execute('DROP TABLE _orm_migrations');
        $this->connection->execute('CREATE TABLE _orm_migrations (id INTEGER PRIMARY KEY)');
        self::assertNotSame('', $this->failure('migrate:status'), 'the history cannot be read');
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function versionsIn(array $lines): array
    {
        preg_match_all('/\d{8}_\d{6}_\d{6}/', implode("\n", $lines), $versions);

        return $versions[0];
    }

    /** @return array<string, list<array<string, mixed>>> the schema, and the history without the time of each run */
    private static function contentOf(DatabaseConnection $connection): array
    {
        $tables = $connection->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'table' ORDER BY name");

        return ['schema' => $tables, 'history' => $tables === [] ? [] : $connection->fetchAll('SELECT version, description FROM _orm_migrations ORDER BY version')];
    }

    private function failure(string $command): string
    {
        $output = new BufferedOutput(decorated: false);
        self::assertSame(ExitCode::Failure, $this->console->run($command, new ArrayInput(), $output)->exitCode);

        return $output->fetch();
    }

    /**
     * @param array<string, string> $arguments
     *
     * @return list<string>
     */
    private function dispatch(string $command, array $arguments = []): array
    {
        $output = new BufferedOutput(decorated: false);
        $result = $this->console->run($command, new ArrayInput($arguments), $output);
        $text   = $output->fetch();

        self::assertSame(ExitCode::Success, $result->exitCode, $text);

        return array_values(array_filter(explode("\n", $text), static fn(string $line): bool => $line !== ''));
    }
}

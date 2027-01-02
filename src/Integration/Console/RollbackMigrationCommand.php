<?php

declare(strict_types=1);

namespace KaririCode\ORM\Integration\Console;

use KaririCode\Console\Attribute\AsCommand;
use KaririCode\Console\Contract\Command;
use KaririCode\Console\Contract\Input;
use KaririCode\Console\Contract\InputDefinition;
use KaririCode\Console\Contract\Output;
use KaririCode\Console\Core\Formatter\AnsiFormatter;
use KaririCode\Console\Enum\ExitCode;
use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\ORM\Core\Migration\MigrationDirectory;
use KaririCode\ORM\Core\Migration\MigrationExecutor;

/**
 * migrate:rollback: reverts the migration of the application's migration
 * directory that was applied last, whatever its version, and prints its
 * version (ADR-023).
 *
 * Preconditions: the file of the last applied version is still in the
 * directory (MigrationNotFoundException, exit 1, otherwise).
 *
 * Thread-safety: concurrent runs take turns on the migration lock of
 * MigrationExecutor.
 *
 * Side effects: schema changes and _orm_migrations writes; lines to Output.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Console\Core\Input\ArrayInput;
 * use KaririCode\Console\Core\Output\BufferedOutput;
 * use KaririCode\Console\Enum\ExitCode;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\MigrationDirectory;
 * use KaririCode\ORM\Core\Migration\MigrationExecutor;
 * use KaririCode\ORM\Core\Migration\MigrationGenerator;
 * use KaririCode\ORM\Core\Migration\MigrationRepository;
 * use KaririCode\ORM\Integration\Console\RollbackMigrationCommand;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $path = sys_get_temp_dir() . '/orm-rollback-' . getmypid();
 * $file = (new MigrationGenerator())->blank('Create the users table', $path, 'Shop\\Migration');
 * $executor = new MigrationExecutor($db, new MigrationRepository($db));
 * $directory = new MigrationDirectory($path, 'Shop\\Migration');
 * $executor->migrate($directory->migrations());
 *
 * $output = new BufferedOutput();
 * $exit = (new RollbackMigrationCommand($executor, $directory))->execute(new ArrayInput(), $output);
 * unlink($file);
 * rmdir($path);
 *
 * assert($exit === ExitCode::Success && str_contains($output->fetch(), 'reverted'));
 * ```
 *
 * References: SPEC-001 §10.3; ADR-023.
 *
 * @api
 */
#[AsCommand(name: 'migrate:rollback', description: 'Revert the last applied migration')]
final class RollbackMigrationCommand implements Command
{
    public private(set) string $name = 'migrate:rollback';

    public private(set) string $description = 'Revert the last applied migration';

    public function __construct(
        private readonly MigrationExecutor $executor,
        private readonly MigrationDirectory $directory,
    ) {}

    #[\Override]
    public function configure(InputDefinition $definition): void {}

    #[\Override]
    public function execute(Input $input, Output $output): ExitCode
    {
        try {
            $version = $this->executor->rollback($this->directory->migrations());
            $output->writeln($version === null ? 'Nothing to roll back.' : "<info>  reverted</info>  {$version}");

            return ExitCode::Success;
        } catch (ExceptionInterface $e) {
            $output->writeln('<e>✗ ' . AnsiFormatter::escape($e->getMessage()) . '</e>');

            return ExitCode::Failure;
        }
    }
}

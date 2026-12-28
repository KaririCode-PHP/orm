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
 * migrate: applies the pending migrations of the application's migration
 * directory in version order, each in its own transaction, and prints the
 * versions it applied (ADR-023).
 *
 * Preconditions: the migration files load (MigrationDirectory); a
 * migration that fails rolls back and stops the run with exit 1.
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
 * use KaririCode\ORM\Integration\Console\MigrateCommand;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $path = sys_get_temp_dir() . '/orm-migrate-' . getmypid();
 * $file = (new MigrationGenerator())->blank('Create the users table', $path, 'Shop\\Migration');
 *
 * $command = new MigrateCommand(
 *     new MigrationExecutor($db, new MigrationRepository($db)),
 *     new MigrationDirectory($path, 'Shop\\Migration'),
 * );
 * $output = new BufferedOutput();
 * $exit = $command->execute(new ArrayInput(), $output);
 * unlink($file);
 * rmdir($path);
 *
 * assert($exit === ExitCode::Success && str_contains($output->fetch(), 'applied'));
 * ```
 *
 * References: SPEC-001 §10.3; ADR-023.
 *
 * @api
 */
#[AsCommand(name: 'migrate', description: 'Apply the pending migrations')]
final class MigrateCommand implements Command
{
    public private(set) string $name = 'migrate';

    public private(set) string $description = 'Apply the pending migrations';

    public function __construct(
        private readonly MigrationExecutor $executor,
        private readonly MigrationDirectory $directory,
    ) {}

    #[\Override]
    public function configure(InputDefinition $definition): void
    {
        $definition->addOption(new \KaririCode\Console\ValueObject\OptionDescriptor(name: 'dry-run', description: 'List pending versions without applying them', acceptsValue: false));
    }

    #[\Override]
    public function execute(Input $input, Output $output): ExitCode
    {
        try {
            $migrations = $this->directory->migrations();
            if ($input->getOption('dry-run') === true) {
                foreach ($this->executor->dryRun($migrations) as $migration) {
                    $output->writeln('  pending  ' . AnsiFormatter::escape($migration->version()));
                }

                return ExitCode::Success;
            }
            $applied = $this->executor->migrate($migrations);

            if ($applied === []) {
                $output->writeln('Nothing to migrate.');
            }

            foreach ($applied as $version) {
                $output->writeln("<info>  applied</info>  {$version}");
            }

            return ExitCode::Success;
        } catch (ExceptionInterface $e) {
            $output->writeln('<e>✗ ' . AnsiFormatter::escape($e->getMessage()) . '</e>');

            return ExitCode::Failure;
        }
    }
}

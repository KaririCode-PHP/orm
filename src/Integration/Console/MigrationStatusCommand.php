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
 * migrate:status: lists, in version order, the migrations of the
 * application's migration directory that migrate would apply (ADR-023).
 *
 * Preconditions: the migration files load (MigrationDirectory).
 *
 * Thread-safety: reads only; a database without _orm_migrations stays so.
 *
 * Side effects: lines to Output.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Console\Core\Input\ArrayInput;
 * use KaririCode\Console\Core\Output\BufferedOutput;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Core\Migration\MigrationDirectory;
 * use KaririCode\ORM\Core\Migration\MigrationExecutor;
 * use KaririCode\ORM\Core\Migration\MigrationGenerator;
 * use KaririCode\ORM\Core\Migration\MigrationRepository;
 * use KaririCode\ORM\Integration\Console\MigrationStatusCommand;
 *
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $path = sys_get_temp_dir() . '/orm-status-' . getmypid();
 * $file = (new MigrationGenerator())->blank('Create the users table', $path, 'Shop\\Migration');
 *
 * $command = new MigrationStatusCommand(
 *     new MigrationExecutor($db, new MigrationRepository($db)),
 *     new MigrationDirectory($path, 'Shop\\Migration'),
 * );
 * $output = new BufferedOutput();
 * $command->execute(new ArrayInput(), $output);
 * unlink($file);
 * rmdir($path);
 *
 * assert(str_contains($output->fetch(), 'Create the users table'));
 * ```
 *
 * References: SPEC-001 §10.3; ADR-023.
 *
 * @api
 */
#[AsCommand(name: 'migrate:status', description: 'List the migrations that migrate would apply')]
final class MigrationStatusCommand implements Command
{
    public private(set) string $name = 'migrate:status';

    public private(set) string $description = 'List the migrations that migrate would apply';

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
            $pending = $this->executor->dryRun($this->directory->migrations());

            if ($pending === []) {
                $output->writeln('Nothing to migrate.');
            }

            foreach ($pending as $migration) {
                $output->writeln("<comment>  pending</comment>  {$migration->version()}  " . AnsiFormatter::escape($migration->description()));
            }

            return ExitCode::Success;
        } catch (ExceptionInterface $e) {
            $output->writeln('<e>✗ ' . AnsiFormatter::escape($e->getMessage()) . '</e>');

            return ExitCode::Failure;
        }
    }
}

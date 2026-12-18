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
 * Thread-safety: reads only; it creates _orm_migrations when missing.
 *
 * Side effects: lines to Output.
 *
 * Example:
 *
 *     php bin/console migrate:status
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
            $pending = $this->executor->pending($this->directory->migrations());

            if ($pending === []) {
                $output->writeln('Nothing to migrate.');
            }

            foreach ($pending as $migration) {
                $output->writeln("<comment>  pending</comment>  {$migration->version()}  " . AnsiFormatter::escape($migration->description()));
            }

            return ExitCode::Success;
        } catch (ExceptionInterface $e) {
            $output->writeln('<error>✗ ' . AnsiFormatter::escape($e->getMessage()) . '</error>');

            return ExitCode::Failure;
        }
    }
}

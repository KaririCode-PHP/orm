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
use KaririCode\Console\ValueObject\ArgumentDescriptor;
use KaririCode\ORM\Core\Migration\MigrationDirectory;
use KaririCode\ORM\Core\Migration\MigrationGenerator;

/**
 * make:migration: writes an empty migration into the application's
 * migration directory, named by its version, with the description given;
 * the developer fills in up() and down() (ADR-023).
 *
 * Preconditions: the description is not blank (exit 1 otherwise); two
 * runs in the same microsecond take the same version and the second fails.
 *
 * Thread-safety: stateless between dispatches.
 *
 * Side effects: creates the directory when missing and writes one file;
 * lines to Output.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Console\Core\ConcreteInputDefinition;
 * use KaririCode\Console\Core\Input\ArrayInput;
 * use KaririCode\Console\Core\Output\BufferedOutput;
 * use KaririCode\Console\Enum\ExitCode;
 * use KaririCode\ORM\Core\Migration\MigrationDirectory;
 * use KaririCode\ORM\Core\Migration\MigrationGenerator;
 * use KaririCode\ORM\Integration\Console\MakeMigrationCommand;
 *
 * $path = sys_get_temp_dir() . '/orm-make-' . getmypid();
 * $command = new MakeMigrationCommand(new MigrationGenerator(), new MigrationDirectory($path));
 * $output = new BufferedOutput();
 *
 * $definition = new ConcreteInputDefinition();
 * $command->configure($definition);
 * $input = new ArrayInput(['description' => 'Create the users table']);
 * $input->parse($definition);   // the console does these two steps before execute()
 * $exit = $command->execute($input, $output);
 * $files = glob($path . '/Migration_*.php');
 * array_map(unlink(...), $files);
 * rmdir($path);
 *
 * assert($exit === ExitCode::Success && count($files) === 1);
 * ```
 *
 * References: ADR-023.
 *
 * @api
 */
#[AsCommand(name: 'make:migration', description: 'Write an empty migration to fill in')]
final class MakeMigrationCommand implements Command
{
    public private(set) string $name = 'make:migration';

    public private(set) string $description = 'Write an empty migration to fill in';

    public function __construct(
        private readonly MigrationGenerator $generator,
        private readonly MigrationDirectory $directory,
    ) {}

    #[\Override]
    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new ArgumentDescriptor(
            name: 'description',
            description: 'What the migration does, such as "Create the users table"',
            required: true,
        ));
    }

    #[\Override]
    public function execute(Input $input, Output $output): ExitCode
    {
        try {
            $description = self::text($input->getArgument('description'));

            if ($description === '') {
                $output->writeln('<e>✗ make:migration takes a description, such as "Create the users table".</e>');

                return ExitCode::Failure;
            }

            $path = $this->generator->blank(description: $description, directory: $this->directory->path, namespace: $this->directory->namespace);
            $output->writeln('<info>  created</info>  ' . AnsiFormatter::escape($path));

            return ExitCode::Success;
        } catch (ExceptionInterface $e) {
            $output->writeln('<e>✗ ' . AnsiFormatter::escape($e->getMessage()) . '</e>');

            return ExitCode::Failure;
        }
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }
}

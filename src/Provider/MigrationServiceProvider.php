<?php

declare(strict_types=1);

namespace KaririCode\ORM\Provider;

use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\ORM\Contract\DatabaseConnection;
use KaririCode\ORM\Core\Migration\MigrationDirectory;
use KaririCode\ORM\Core\Migration\MigrationExecutor;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Core\Migration\MigrationRepository;
use KaririCode\ORM\Exception\ServiceBindingException;
use KaririCode\ORM\Integration\Console\MakeMigrationCommand;
use KaririCode\ORM\Integration\Console\MigrateCommand;
use KaririCode\ORM\Integration\Console\MigrationStatusCommand;
use KaririCode\ORM\Integration\Console\RollbackMigrationCommand;

/**
 * Binds the migrations of an application and the four migration commands
 * of kariricode/console: migrate, migrate:rollback, migrate:status and
 * make:migration (ADR-023).
 *
 * The commands are built when the console resolves them, so an HTTP
 * request does not load them.
 *
 * Preconditions: the container binds the DatabaseConnection, as
 * OrmServiceProvider does; $directory is absolute.
 *
 * Thread-safety: register() only binds; the services follow their own
 * rules.
 *
 * Side effects: binds services in the container.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Contract\DI\BindableContainer;
 * use KaririCode\ORM\Contract\DatabaseConnection;
 * use KaririCode\ORM\Core\Connection\Connection;
 * use KaririCode\ORM\Core\Connection\ConnectionConfig;
 * use KaririCode\ORM\Integration\Console\MigrateCommand;
 * use KaririCode\ORM\Provider\MigrationServiceProvider;
 *
 * $container = new class implements BindableContainer {
 *     private array $bindings = [];
 *     private array $services = [];
 *     public function get(string $id): mixed
 *     {
 *         return $this->services[$id] ??= ($this->bindings[$id])();
 *     }
 *     public function has(string $id): bool { return isset($this->bindings[$id]); }
 *     public function bind(
 *         string $abstract, callable|string|null $concrete, bool $singleton = false,
 *     ): void
 *     {
 *         $this->bindings[$abstract] = $concrete;
 *     }
 *     public function instance(string $abstract, mixed $value): void
 *     {
 *         $this->services[$abstract] = $value;
 *     }
 * };
 * $db = new Connection(new ConnectionConfig('sqlite::memory:', '', ''));
 * $container->instance(DatabaseConnection::class, $db);
 *
 * (new MigrationServiceProvider(directory: __DIR__ . '/database/migrations'))->register($container);
 *
 * assert($container->get(MigrateCommand::class)->name === 'migrate');
 * ```
 *
 * References: ADR-023; kariricode/contract ServiceProvider.
 *
 * @api
 */
final readonly class MigrationServiceProvider implements ServiceProvider
{
    /**
     * @param string $directory where the migration files are, created by make:migration when missing
     * @param string $namespace the namespace of the migration classes
     */
    public function __construct(
        private string $directory,
        private string $namespace = 'App\\Migration',
    ) {}

    #[\Override]
    public function register(BindableContainer $container): void
    {
        $directory = new MigrationDirectory(path: $this->directory, namespace: $this->namespace);

        $container->bind(abstract: MigrationDirectory::class, concrete: static fn(): MigrationDirectory => $directory, singleton: true);
        $container->bind(abstract: MigrationExecutor::class, concrete: static fn(): MigrationExecutor => self::executor($container), singleton: true);
        $container->bind(abstract: MigrateCommand::class, concrete: static fn(): MigrateCommand => new MigrateCommand(self::resolve($container, MigrationExecutor::class), $directory), singleton: true);
        $container->bind(abstract: RollbackMigrationCommand::class, concrete: static fn(): RollbackMigrationCommand => new RollbackMigrationCommand(self::resolve($container, MigrationExecutor::class), $directory), singleton: true);
        $container->bind(abstract: MigrationStatusCommand::class, concrete: static fn(): MigrationStatusCommand => new MigrationStatusCommand(self::resolve($container, MigrationExecutor::class), $directory), singleton: true);
        $container->bind(abstract: MakeMigrationCommand::class, concrete: static fn(): MakeMigrationCommand => new MakeMigrationCommand(new MigrationGenerator(), $directory), singleton: true);
    }

    #[\Override]
    public function boot(): void {}

    private static function executor(BindableContainer $container): MigrationExecutor
    {
        $connection = self::resolve($container, DatabaseConnection::class);

        return new MigrationExecutor($connection, new MigrationRepository($connection));
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function resolve(BindableContainer $container, string $id): object
    {
        return self::typed(service: $container->get($id), id: $id);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private static function typed(mixed $service, string $id): object
    {
        return $service instanceof $id ? $service : throw ServiceBindingException::invalidBinding($id);
    }
}

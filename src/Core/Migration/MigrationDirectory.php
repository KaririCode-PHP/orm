<?php

declare(strict_types=1);

namespace KaririCode\ORM\Core\Migration;

/**
 * The migrations of an application, one class per file in a directory, as
 * MigrationGenerator writes them: Migration_20261218_120000_000000.php
 * declares <namespace>\Migration_20261218_120000_000000.
 *
 * migrations() requires each file once and returns, sorted by version(),
 * the classes that implement Migration; a directory that does not exist
 * holds none, so a new application migrates nothing until make:migration
 * writes the first file.
 *
 * Preconditions: each file declares the class its name gives, in
 * $namespace, with a constructor that takes no argument.
 *
 * Thread-safety: stateless; PHP requires each file once per process.
 *
 * Side effects: loads the migration files.
 *
 * Example:
 *
 * ```php
 * use KaririCode\ORM\Core\Migration\MigrationDirectory;
 * use KaririCode\ORM\Core\Migration\MigrationGenerator;
 *
 * $path = sys_get_temp_dir() . '/shop-migrations-' . getmypid();
 * $file = (new MigrationGenerator())->blank('Add order notes', $path, 'Shop\\Migration');
 *
 * $migrations = (new MigrationDirectory($path, 'Shop\\Migration'))->migrations();
 * unlink($file);
 * rmdir($path);
 *
 * assert(count($migrations) === 1 && $migrations[0]->description() === 'Add order notes');
 * ```
 *
 * References: SPEC-001 §10.3; ADR-023.
 *
 * @api
 */
final readonly class MigrationDirectory
{
    public function __construct(
        public string $path,
        public string $namespace = 'App\\Migration',
    ) {}

    /** @return list<Migration> */
    public function migrations(): array
    {
        $migrations = [];

        $files = glob($this->path . '/*.php');

        foreach ($files === false ? [] : $files as $file) {
            /** @psalm-suppress UnresolvableInclude the application's migration files, found by glob() */
            require_once $file;
            $class = $this->namespace . '\\' . basename($file, '.php');

            if (is_subclass_of($class, Migration::class)) {
                $migrations[] = new $class();
            }
        }

        usort($migrations, static fn(Migration $a, Migration $b): int => strcmp($a->version(), $b->version()));

        return $migrations;
    }
}

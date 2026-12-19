<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Unit\Core\Migration;

use KaririCode\ORM\Core\Migration\Migration;
use KaririCode\ORM\Core\Migration\MigrationDirectory;
use KaririCode\ORM\Core\Migration\MigrationGenerator;
use KaririCode\ORM\Tests\Support\FrozenClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrationDirectory::class)]
#[CoversClass(MigrationGenerator::class)]
final class MigrationDirectoryTest extends TestCase
{
    #[Test]
    public function loadsTheBlankMigrationsOfMakeMigrationInVersionOrder(): void
    {
        $path      = sys_get_temp_dir() . '/orm-migrations-' . bin2hex(random_bytes(6));
        $namespace = 'App\\Migration\\Directory' . bin2hex(random_bytes(4));
        $clock     = new FrozenClock('2026-12-18 11:59:00.000000');
        $generator = new MigrationGenerator($clock);

        $generator->blank(description: "Create the users' table", directory: $path, namespace: $namespace);
        $clock->advance(60);
        $generator->blank(description: 'Add the email index', directory: $path, namespace: $namespace);

        $migrations = (new MigrationDirectory(path: $path, namespace: $namespace))->migrations();

        self::assertSame(['20261218_115900_000000', '20261218_120000_000000'], array_map(static fn(Migration $migration): string => $migration->version(), $migrations));
        self::assertSame("Create the users' table", $migrations[0]->description());

        $files = glob($path . '/*.php');
        array_map(unlink(...), $files === false ? [] : $files);
        rmdir($path);
    }

    #[Test]
    public function aMissingDirectoryHoldsNoMigration(): void
    {
        self::assertSame([], (new MigrationDirectory('/nonexistent/' . bin2hex(random_bytes(6))))->migrations());
    }
}

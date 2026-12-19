<?php

declare(strict_types=1);

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Integration\Console\MakeMigrationCommand;
use KaririCode\ORM\Integration\Console\MigrateCommand;
use KaririCode\ORM\Integration\Console\MigrationStatusCommand;
use KaririCode\ORM\Integration\Console\RollbackMigrationCommand;
use KaririCode\ORM\Provider\MigrationServiceProvider;
use KaririCode\ORM\Provider\OrmServiceProvider;

// kariricode/orm, written by kcli add orm and removed by kcli remove orm.
// DATABASE_URL, DATABASE_USER and DATABASE_PASSWORD in .env choose the
// database; without DATABASE_URL the application uses var/app.sqlite.
return static fn (EnvironmentResolver $environment): array => [
    'providers' => [
        new OrmServiceProvider(static fn (): ConnectionConfig => new ConnectionConfig(
            dsn: $environment->get('DATABASE_URL') ?: 'sqlite:' . dirname(__DIR__, 2) . '/var/app.sqlite',
            username: $environment->get('DATABASE_USER') ?: '',
            password: $environment->get('DATABASE_PASSWORD') ?: '',
        )),
        new MigrationServiceProvider(directory: dirname(__DIR__, 2) . '/database/migrations'),
    ],
    'commands' => [
        MigrateCommand::class,
        RollbackMigrationCommand::class,
        MigrationStatusCommand::class,
        MakeMigrationCommand::class,
    ],
];

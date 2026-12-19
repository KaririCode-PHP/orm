#!/usr/bin/env php
<?php

declare(strict_types=1);

use OrmBench\Pg\Bench;
use OrmBench\Pg\Database;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/Database.php';
require __DIR__ . '/Model.php';
require __DIR__ . '/Store.php';
require __DIR__ . '/Bench.php';
require __DIR__ . '/Micro.php';

function bounded(string $value, int $min, int $max): int
{
    $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($int === false) {
        throw new InvalidArgumentException("Expected integer in [{$min}, {$max}].");
    }

    return $int;
}

function emit(array $payload): void
{
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
}

try {
    $mode = $argv[1] ?? 'help';
    if ($mode === '_worker') {
        [, , $engine, $schema, $index, $workers, $count, $rate, $rows, $profile] = $argv;
        emit(Bench::worker($engine, $schema, (int) $index, (int) $workers, (int) $count, (int) $rate, (int) $rows, $profile));
        exit(0);
    }
    if ($mode === 'map') {
        emit(\OrmBench\Pg\Micro::mapping($argv[2] ?? 'kariri', bounded($argv[3] ?? '10000', 1, 100000)));
        exit(0);
    }
    if (!in_array($mode, ['smoke', 'load', 'sql'], true)) {
        fwrite(STDERR, "Usage: php run.php smoke | map ENGINE [rows] | sql or load [rows-per-tenant] [arrivals] [rate/s] [workers] [blocks] [uniform|hot]\n");
        exit($mode === 'help' ? 0 : 2);
    }

    $rows = bounded($argv[2] ?? '10000', 100, 500000);
    $count = bounded($argv[3] ?? '1000', 100, 150000);
    $rate = bounded($argv[4] ?? '200', 1, 20000);
    $workers = bounded($argv[5] ?? '2', 1, 32);
    $blocks = bounded($argv[6] ?? '4', 1, 128);
    $profile = $argv[7] ?? 'uniform';
    Bench::expect(in_array($profile, ['uniform', 'hot'], true), 'Choose uniform or hot.');
    $owner = Database::pdo(owner: true);
    $pdo = $owner->query("SELECT current_setting('server_version'), current_setting('fsync'), current_setting('synchronous_commit'), current_setting('transaction_isolation')")->fetch(PDO::FETCH_NUM);
    Bench::expect($pdo[1] === 'on' && $pdo[2] === 'on', 'Require fsync and synchronous_commit for matched durability.');
    emit(['type' => 'manifest', 'php' => PHP_VERSION, 'pg' => $pdo, 'opcache' => ini_get('opcache.enable_cli'), 'jit' => ini_get('opcache.jit'),
        'rows_per_tenant' => $rows, 'arrivals' => $count, 'rate' => $rate, 'workers' => $workers, 'blocks' => $blocks, 'profile' => $profile,
        'packages' => array_combine(['doctrine/orm', 'doctrine/dbal', 'illuminate/database'], array_map(
            \Composer\InstalledVersions::getPrettyVersion(...),
            ['doctrine/orm', 'doctrine/dbal', 'illuminate/database'],
        )), 'orm_revision' => getenv('ORM_BENCH_REVISION') ?: 'unrecorded']);

    $failed = false;
    for ($block = 0; $block < ($mode === 'smoke' ? 1 : $blocks); ++$block) {
        $engines = Bench::ENGINES;
        $offset = $block % count($engines);
        $engines = [...array_slice($engines, $offset), ...array_slice($engines, 0, $offset)];
        if (intdiv($block, count($engines)) % 2 !== 0) {
            $engines = array_reverse($engines);
        }
        foreach ($engines as $engine) {
            $schema = 'ob_' . bin2hex(random_bytes(8));
            Database::seed($owner, $schema, $rows);
            try {
                if ($mode === 'smoke') {
                    emit(['type' => 'smoke', 'engine' => $engine, 'check' => Bench::smoke($engine, $owner, $schema)]);
                    continue;
                }

                if ($mode === 'sql') {
                    $store = Bench::store($engine, $schema);
                    $store->replayScan(1, $rows);
                    emit(['type' => 'sql', 'block' => $block, 'engine' => $engine, 'result' => $store->replayScan(1, $rows)]);
                    continue;
                }

                $data = Bench::runLoad($engine, $schema, $count, $rate, $workers, $rows, $profile);
                $summary = Bench::summarize($data, $count, $rate);
                $check = Bench::verify($owner, $summary['statuses']['created'] ?? 0);
                $failed = $failed || (($summary['statuses']['error'] ?? 0) > 0) || $summary['dropped'] > 0;
                emit(['type' => 'load', 'block' => $block, 'engine' => $engine, 'summary' => $summary, 'check' => $check, 'workers' => $data]);
            } finally {
                // Only an internally generated sandbox schema is eligible for cleanup.
                $owner->exec("DROP SCHEMA {$schema} CASCADE");
            }
        }
    }
    exit($failed ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

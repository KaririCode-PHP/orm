<?php

declare(strict_types=1);

use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Core\Connection\ConnectionConfig;
use KaririCode\ORM\Tests\Support\SessionFactory;

require __DIR__ . '/../vendor/autoload.php';

$driver = $argv[1] ?? '';
if (!in_array($driver, ['pgsql', 'mysql'], true) || !function_exists('pcntl_fork')) {
    throw new RuntimeException('Use pgsql or mysql with the CLI pcntl extension and a disposable database.');
}
$prefix = 'ORM_TEST_' . strtoupper($driver);
$dsn = getenv($prefix . '_DSN') ?: throw new RuntimeException('Missing test DSN');
$config = new ConnectionConfig($dsn, (string) getenv($prefix . '_USER'), (string) getenv($prefix . '_PASSWORD'));
$table = 'orm_deadlock_' . bin2hex(random_bytes(8));
$db = new Connection($config);
if ($db->driverName() !== $driver) {
    throw new RuntimeException('Unexpected PDO driver');
}
$db->execute("CREATE TABLE $table (id INTEGER PRIMARY KEY, qty INTEGER NOT NULL)" . ($driver === 'mysql' ? ' ENGINE=InnoDB' : ''));
$children = [];
$dir = sys_get_temp_dir() . '/' . $table;

$created = false;
try {
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('Cannot create barrier directory');
    }
    $created = true;
    $db->execute("INSERT INTO $table VALUES (1, 0), (2, 0)");
    // Open all worker sockets after forking. No PDO connection may cross the fork.
    unset($db);
    foreach ([1, 2] as $id) {
        $pid = pcntl_fork();
        if ($pid < 0) {
            throw new RuntimeException('Fork failed');
        }
        if ($pid > 0) {
            $children[] = $pid;
            continue;
        }
        try {
            $worker = new Connection($config);
            $key = random_int(1, 1_000_000_000);
            $attempts = 0;
            $session = SessionFactory::create($worker);
            $session->retryTransaction(static function () use ($worker, $table, $dir, $id, $key, &$attempts): void {
                $worker->acquireAdvisoryLock($key);
                $peer = 3 - $id;
                $sql = "UPDATE $table SET qty = qty + 1 WHERE id = ?";
                $worker->execute($sql, [$id]);
                if (++$attempts === 1) {
                    touch("$dir/ready$id");
                    $deadline = hrtime(true) + 5_000_000_000;
                    while (!is_file("$dir/ready$peer")) {
                        if (hrtime(true) > $deadline) {
                            throw new RuntimeException('Peer failed to acquire its first lock');
                        }
                        usleep(1000);
                    }
                }
                $worker->execute($sql, [$peer]);
            });
            $observer = new Connection($config);
            $observer->beginTransaction();
            if (!$observer->tryAdvisoryLock($key)) {
                throw new RuntimeException('Leaked advisory lock after commit');
            }
            $observer->commit();
            file_put_contents("$dir/count$id", (string) $attempts);
            exit(0);
        } catch (Throwable $error) {
            fwrite(STDERR, $error::class . ' ' . $error->getMessage() . PHP_EOL);
            exit(1);
        }
    }
    $ok = true;
    while (($pid = array_pop($children)) !== null) {
        pcntl_waitpid($pid, $status);
        $ok = $ok && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
    }
    if (!$ok) {
        throw new RuntimeException('At least one transaction failed');
    }
    $db = new Connection($config);
    $counts = [(int) file_get_contents("$dir/count1"), (int) file_get_contents("$dir/count2")];
    sort($counts);
    $quantities = array_map('intval', array_column($db->fetchAll("SELECT qty FROM $table ORDER BY id"), 'qty'));
    if ($counts !== [1, 2] || $quantities !== [2, 2]) {
        throw new RuntimeException('Expected one victim, one replay and two committed increments per row');
    }
    echo "$driver deadlock replay passed", PHP_EOL;
} finally {
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }
    if ($created) {
        foreach (['ready1', 'ready2', 'count1', 'count2'] as $name) {
            if (is_file("$dir/$name")) {
                unlink("$dir/$name");
            }
        }
        rmdir($dir);
    }
    ($db ?? new Connection($config))->execute("DROP TABLE $table");
}

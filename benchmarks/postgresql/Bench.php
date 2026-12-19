<?php

declare(strict_types=1);

namespace OrmBench\Pg;

final class Bench
{
    public const array ENGINES = ['kariri', 'doctrine', 'eloquent', 'pdo'];

    public static function store(string $engine, string $schema): Store
    {
        if ($engine === 'doctrine') {
            return new DoctrineStore($schema);
        }
        $pdo = Database::pdo();
        Database::scope($pdo, $schema);

        return match ($engine) {
            'kariri' => new KaririStore($pdo),
            'eloquent' => new EloquentStore($pdo),
            'pdo' => new PdoStore($pdo),
            default => throw new \InvalidArgumentException('Unknown persistence adapter.'),
        };
    }

    public static function verify(\PDO $owner, int $expectedCreated): array
    {
        $totals = $owner->query(<<<'SQL'
            SELECT (SELECT COUNT(*) FROM reservations) AS reservations,
                   (SELECT COUNT(*) FROM outbox) AS events,
                   (SELECT COALESCE(SUM(quantity), 0) FROM reservations) AS quantity,
                   (SELECT COALESCE(SUM(100 - available), 0) FROM stock) AS deducted,
                   (SELECT COUNT(*) FROM reservations r LEFT JOIN outbox o USING (tenant_id, id)
                       WHERE o.quantity IS DISTINCT FROM r.quantity) AS event_mismatches,
                   (SELECT COUNT(*) FROM stock s LEFT JOIN
                       (SELECT tenant_id, stock_id, SUM(quantity) AS consumed
                        FROM reservations GROUP BY tenant_id, stock_id) u
                       ON s.tenant_id = u.tenant_id AND s.id = u.stock_id
                       WHERE 100 - s.available <> COALESCE(u.consumed, 0)) AS stock_mismatches
            SQL)->fetch(\PDO::FETCH_ASSOC);
        $totals = array_map(intval(...), $totals);
        if ($totals['reservations'] !== $expectedCreated || $totals['events'] !== $expectedCreated
            || $totals['quantity'] !== $totals['deducted'] || $totals['event_mismatches'] !== 0 || $totals['stock_mismatches'] !== 0) {
            throw new \RuntimeException('Persistence invariant failed: ' . json_encode($totals, JSON_THROW_ON_ERROR));
        }

        return $totals;
    }

    public static function smoke(string $engine, \PDO $owner, string $schema): array
    {
        $store = self::store($engine, $schema);
        $a = Database::TENANT_STRIDE + 1;
        $b = 2 * Database::TENANT_STRIDE + 1;
        $pdo = Database::pdo();
        Database::scope($pdo, $schema);

        self::expect($pdo->query('SELECT COUNT(*) FROM stock')->fetchColumn() === 0, 'A request without a tenant must see zero rows.');
        $pdo->beginTransaction();
        $pdo->query("SELECT set_config('kcbench.tenant','1',true)")->fetchColumn();
        self::expect($pdo->query('SELECT COUNT(*) FROM stock WHERE tenant_id=2')->fetchColumn() === 0, 'PostgreSQL RLS rejects cross-tenant reads.');
        $pdo->rollBack();

        self::expect($store->run('read', 1, $a - 1, 1)['items'][0] === ['id' => $a, 'available' => 100], 'Catalog shape and ordering.');
        self::expect($store->run('buy', 1, $a, 1, 2)['status'] === 'created', 'Create.');
        self::expect($store->run('buy', 1, $a, 1, 2)['status'] === 'replayed', 'Replay.');
        self::expect($store->run('buy', 1, $a, 1, 3)['status'] === 'conflict', 'Conflict.');
        self::expect($store->run('buy', 1, $a + 1, 1, 2)['status'] === 'conflict', 'Same key, another SKU.');
        self::expect($store->run('buy', 2, $a, 2, 1)['status'] === 'not_found', 'Another tenant cannot write stock.');
        self::expect($store->run('buy', 2, $b, 1, 3)['status'] === 'created', 'Other tenant may reuse logical request key.');
        self::expect($store->run('rollback', 1, $a, 3, 5)['status'] === 'rolled_back', 'Rollback after all writes.');
        self::expect($store->run('buy', 1, $a, 4, 200)['status'] === 'out_of_stock', 'No overselling.');
        self::expect($store->run('read', 1, $a - 1, 5)['items'][0]['available'] === 98, 'No change on rollback, replay or conflict.');

        return self::verify($owner, 2);
    }

    public static function expect(bool $condition, string $description): void
    {
        if (!$condition) {
            throw new \RuntimeException($description);
        }
    }

    public static function worker(string $engine, string $schema, int $index, int $workers, int $count, int $rate, int $rows, string $profile): array
    {
        $store = self::store($engine, $schema);
        // Warm PHP and database metadata without mutating the benchmark fixture.
        for ($i = 0; $i < 20; ++$i) {
            $store->run('read', 1 + ($i % 2), Database::TENANT_STRIDE * (1 + ($i % 2)), 0);
        }
        echo "ready\n";
        fflush(STDOUT);
        $epoch = (int) trim((string) fgets(STDIN));
        self::expect($epoch > 0, 'Missing arrival epoch.');
        $period = 1_000_000_000 / $rate;
        $expires = $epoch + (int) ceil($count * $period) + 2_000_000_000;
        $samples = [];
        $dropped = [];

        // An independent trace, partitioned round-robin across fixed workers.
        // Slow operations never push back the intended arrival time of later ones.
        for ($i = $index; $i < $count; $i += $workers) {
            $due = $epoch + (int) round($i * $period);
            $remaining = $due - hrtime(true);
            if ($remaining > 0) {
                time_nanosleep(intdiv($remaining, 1_000_000_000), $remaining % 1_000_000_000);
            }
            $tenant = 1 + (($i * 17 + intdiv($i, 4)) % 2);
            $bucket = ($i * 7 + intdiv($i, 10)) % 20;
            $operation = $bucket < 14 ? 'read' : ($bucket === 19 ? 'rollback' : 'buy');
            $sku = $profile === 'hot' && $i % 8 !== 0 ? 1 + $i % 4 : 1 + ($i * 9973 % max(1, $rows - 20));
            $value = $tenant * Database::TENANT_STRIDE + ($operation === 'read' ? $sku - 1 : $sku);
            $start = hrtime(true);
            if ($start > $expires) {
                $dropped[] = [$i, $operation];
                continue;
            }
            $status = 'error';
            $errorType = null;
            try {
                $reply = $store->run($operation, $tenant, $value, $i + 1);
                $encoded = json_encode($reply, JSON_THROW_ON_ERROR);
                if ($operation === 'read') {
                    self::expect(count($reply['items']) === 20, 'Invalid page length.');
                    foreach ($reply['items'] as $offset => $row) {
                        self::expect($row['id'] === $value + $offset + 1 && $row['available'] >= 0, 'Invalid catalog order or scope.');
                    }
                }
                $status = $reply['status'];
            } catch (\Throwable $error) {
                $errorType = $error::class;
            }
            $end = hrtime(true);
            $samples[] = [$i, $operation, $status, ($start - $due) / 1e6, ($end - $start) / 1e6, ($end - $due) / 1e6, $errorType];
        }

        return ['samples' => $samples, 'dropped' => $dropped, 'php_peak_bytes' => memory_get_peak_usage(true)];
    }

    public static function runLoad(string $engine, string $schema, int $count, int $rate, int $workers, int $rows, string $profile): array
    {
        $children = [];
        try {
            for ($i = 0; $i < $workers; ++$i) {
                $process = proc_open(
                    [PHP_BINARY, '-dopcache.enable_cli=' . ini_get('opcache.enable_cli'), '-dopcache.jit=' . ini_get('opcache.jit'), __DIR__ . '/run.php', '_worker', $engine, $schema, (string) $i, (string) $workers, (string) $count, (string) $rate, (string) $rows, $profile],
                    [['pipe', 'r'], ['pipe', 'w'], STDERR],
                    $pipes,
                );
                if (!is_resource($process)) {
                    throw new \RuntimeException('Could not start a worker.');
                }
                $children[] = [$process, $pipes];
            }
            foreach ($children as [, $pipes]) {
                stream_set_timeout($pipes[1], 15);
                self::expect(fgets($pipes[1]) === "ready\n", 'A worker did not start cleanly.');
            }
            $epoch = (string) (hrtime(true) + 250_000_000);
            foreach ($children as [, $pipes]) {
                self::expect(fwrite($pipes[0], $epoch . "\n") === strlen($epoch) + 1, 'Failed to send arrival epoch.');
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], (int) ceil($count / $rate) + 20);
            }
            $out = [];
            foreach ($children as [$process, $pipes]) {
                $payload = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                self::expect(proc_close($process) === 0, 'Worker exited with an error.');
                $out[] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            }

            return $out;
        } finally {
            foreach ($children as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
        }
    }

    public static function summarize(array $workers, int $scheduled, int $rate): array
    {
        $samples = array_merge(...array_column($workers, 'samples'));
        $dropped = array_merge(...array_column($workers, 'dropped'));
        self::expect(count($samples) + count($dropped) === $scheduled, 'Arrival accounting failed.');
        $indices = [...array_column($samples, 0), ...array_column($dropped, 0)];
        sort($indices, SORT_NUMERIC);
        self::expect($indices === range(0, $scheduled - 1), 'Trace contains duplicate or missing arrival IDs.');
        $counts = array_count_values(array_column($samples, 2));
        $perOperation = [];
        foreach (['read', 'buy', 'rollback'] as $type) {
            $ofType = array_values(array_filter($samples, static fn(array $sample): bool => $sample[1] === $type));
            $perOperation[$type] = ['count' => count($ofType), 'p99_ms' => self::percentile(array_column($ofType, 5), 0.99)];
        }
        $nominalMs = $scheduled * 1_000 / $rate;
        $onTime = 0;
        foreach ($samples as [$i, , $status, , , $e2e]) {
            if ($status !== 'error' && $i * 1_000 / $rate + $e2e <= $nominalMs) {
                ++$onTime;
            }
        }

        return ['scheduled' => $scheduled, 'completed' => count($samples), 'dropped' => count($dropped), 'statuses' => $counts,
            'valid_per_second_within_window' => $onTime * 1_000 / $nominalMs,
            'p50_ms' => self::percentile(array_column($samples, 5), 0.50),
            'p95_ms' => self::percentile(array_column($samples, 5), 0.95),
            'p99_ms' => self::percentile(array_column($samples, 5), 0.99),
            'service_p99_ms' => self::percentile(array_column($samples, 4), 0.99),
            'queue_p99_ms' => self::percentile(array_column($samples, 3), 0.99),
            'max_php_peak_bytes' => max(array_column($workers, 'php_peak_bytes')),
            'by_operation' => $perOperation];
    }

    private static function percentile(array $sorted, float $quantile): ?float
    {
        if ($sorted === []) {
            return null;
        }
        sort($sorted, SORT_NUMERIC);

        return $sorted[max(0, (int) ceil(count($sorted) * $quantile) - 1)];
    }
}

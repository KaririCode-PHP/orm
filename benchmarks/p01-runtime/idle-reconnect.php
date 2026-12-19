<?php

declare(strict_types=1);

/* Only the disposable, single-worker database used by this lab. */
$port = (int) $argv[1];
$db = new PDO(getenv('LAB_DSN'), 'kc', getenv('LAB_OWNER_PASSWORD') ?: '');
function request(int $port, string $tenant): array
{
    $ch = curl_init("http://127.0.0.1:$port/");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 3000, CURLOPT_HTTPHEADER => ["X-Lab-Tenant: $tenant"]]);
    $out = curl_exec($ch);
    if (!is_string($out) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('Expected an HTTP 200 response on fresh tenant admission: ' . $out);
    }
    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
}
$getIdle = static function () use ($db): int {
    $backends = $db->query("SELECT pid FROM pg_stat_activity WHERE datname = current_database() AND usename = 'kc_app' AND state = 'idle'")->fetchAll(PDO::FETCH_COLUMN);
    if (count($backends) !== 1) {
        throw new RuntimeException('Expected exactly one idle session in the disposable PostgreSQL instance.');
    }
    return (int) $backends[0];
};
$first = request($port, 'a');
$initialBackend = $getIdle();
$kill = $db->prepare('SELECT pg_terminate_backend(:id, 1000)');
$kill->execute(['id' => $initialBackend]);
if ($kill->fetchColumn() !== true) {
    throw new RuntimeException('Controlled backend termination did not complete.');
}
$second = request($port, 'b');
$newBackend = $getIdle();
if ($first['marker'] !== 'a:1' || $second['marker'] !== 'b:1'
    || $first['pid'] !== $second['pid'] || $second['seq'] !== $first['seq'] + 1
    || $initialBackend === $newBackend || $second['transaction'] !== false) {
    throw new RuntimeException('Worker, backend replacement or tenant invariant failed.');
}
echo json_encode(['worker_pid_stable' => true, 'next_sequence' => $second['seq'], 'backend_replaced' => true, 'tenant_markers' => [$first['marker'], $second['marker']], 'residual_transaction' => false], JSON_THROW_ON_ERROR), PHP_EOL;

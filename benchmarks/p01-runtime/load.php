<?php

declare(strict_types=1);

[$script, $phase, $port, $n, $rate, $offset] = $argv;
$n = (int) $n;
$rate = (int) $rate;
$offset = (int) $offset;
$port = (int) $port;
if ($port < 1024 || $port > 65535 || $rate < 1 || $n < 1 || $n > 12000) {
    throw new InvalidArgumentException('Use an isolated loopback port and a bounded load.');
}
$mh = curl_multi_init();
$running = [];
$results = [];
$submitted = 0;
$start = hrtime(true) + 100_000_000;
$step = 1_000_000_000 / $rate;
$blocked = 0;

while ($submitted < $n || $running !== []) {
    $now = hrtime(true);
    while ($submitted < $n && $now >= $start + $submitted * $step) {
        $i = $submitted++;
        $due = (int) ($start + $i * $step);
        if (count($running) >= 32) {
            ++$blocked;
            continue;
        }
        $tenant = $i % 2 === 0 ? 'a' : 'b';
        $mod = $i % 20;
        $op = match (true) {
            $mod < 2 => 'write',
            $mod < 4 => 'rollback',
            $mod < 6 => 'missing',
            $mod < 8 => 'cross',
            default => 'read',
        };
        $id = match ($op) {
            'write', 'rollback' => $offset + $i,
            'missing' => $offset + $i - 2,
            default => 1,
        };
        $ch = curl_init("http://127.0.0.1:$port/");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ["X-Lab-Op: $op", "X-Lab-Tenant: $tenant", "X-Lab-Id: $id"],
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => 3500,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ]);
        curl_multi_add_handle($mh, $ch);
        $running[spl_object_id($ch)] = [$ch, $op, $tenant, $id, $due, hrtime(true)];
    }
    do {
        $code = curl_multi_exec($mh, $active);
    } while ($code === CURLM_CALL_MULTI_PERFORM);
    if ($code !== CURLM_OK) {
        throw new RuntimeException('curl_multi_exec failed: ' . $code);
    }
    while (($msg = curl_multi_info_read($mh)) !== false) {
        $current = $msg['handle'];
        $key = spl_object_id($current);
        [$ch, $op, $tenant, $id, $due, $sent] = $running[$key];
        $info = curl_getinfo($ch);
        $body = (string) curl_multi_getcontent($ch);
        $decoded = json_decode($body, true);
        $expected = $op === 'read' || $op === 'write' ? "$tenant:$id" : null;
        $valid = $msg['result'] === CURLE_OK
            && $info['http_code'] === ($op === 'rollback' ? 409 : 200)
            && is_array($decoded)
            && array_key_exists('marker', $decoded)
            && $decoded['marker'] === $expected
            && $decoded['published'] === ($op === 'write' ? 1 : 0)
            && $decoded['transaction'] === false;
        $results[] = [
            'indexId' => $id, 'tenant' => $tenant, 'op' => $op,
            'valid' => $valid, 'http' => $info['http_code'], 'pid' => $decoded['pid'] ?? null,
            'seq' => $decoded['seq'] ?? null, 'bytes' => $decoded['php_bytes'] ?? null,
            'allocated' => $decoded['php_allocated'] ?? null,
            'endToEndMs' => (hrtime(true) - $due) / 1e6, 'wireMs' => $info['total_time'] * 1000,
            'dispatchLagMs' => ($sent - $due) / 1e6,
        ] + ($valid ? [] : ['response' => $body, 'curl' => curl_error($ch)]);
        curl_multi_remove_handle($mh, $ch);
        unset($running[$key]);
    }
    $wait = $submitted < $n ? max(0, min(3_000_000, (int) ($start + $submitted * $step - hrtime(true)))) : 3_000_000;
    if ($wait > 0 && $running !== []) {
        if (curl_multi_select($mh, $wait / 1e9) < 0) {
            usleep(100);
        }
    } elseif ($wait > 0) {
        usleep(max(1, intdiv($wait, 1000)));
    }
}
function percentiles(array $xs): array
{
    sort($xs, SORT_NUMERIC);
    $out = [];
    foreach ([50, 95, 99] as $p) {
        $out["p$p"] = $xs[(int) ceil($p / 100 * count($xs)) - 1] ?? null;
    }
    return $out;
}
$invalid = array_values(array_filter($results, static fn(array $r): bool => !$r['valid']));
$seq = array_column($results, 'seq'); sort($seq, SORT_NUMERIC);
$pids = array_values(array_unique(array_column($results, 'pid')));
$memory = array_column(array_slice($results, max(0, count($results) - 500)), 'bytes');
$memoryStart = array_column(array_slice($results, min(500, intdiv(count($results), 3)), min(500, intdiv(count($results), 3))), 'bytes');
$summary = [
    'phase' => $phase, 'offered' => $n, 'sent' => count($results), 'dropped' => $blocked, 'invalid' => count($invalid),
    'pids' => $pids, 'continuousSequence' => $seq !== [] && $seq === range($seq[0], end($seq)),
    'endToEndMs' => percentiles(array_column($results, 'endToEndMs')),
    'wireMs' => percentiles(array_column($results, 'wireMs')),
    'dispatchLagMs' => percentiles(array_column($results, 'dispatchLagMs')),
    'phpBytesStartMedian' => percentiles($memoryStart)['p50'],
    'phpBytesEndMedian' => percentiles($memory)['p50'],
    'incorrect' => array_slice($invalid, 0, 5),
];
echo json_encode(['summary' => $summary, 'raw' => $results], JSON_THROW_ON_ERROR), PHP_EOL;
exit($n === count($results) && $invalid === [] && count($pids) === 1 && $summary['continuousSequence'] ? 0 : 1);

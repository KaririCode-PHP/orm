<?php

declare(strict_types=1);

/* Test-only TCP fault injector. Neither listener nor PostgreSQL is exposed beyond loopback. */
[$script, $runtime, $tree] = $argv;
$root = __DIR__;
$direct = 'pgsql:host=127.0.0.1;port=35432;dbname=orm_test';
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    throw new RuntimeException('Cannot bind local fault injector');
}
$endpoint = stream_socket_get_name($server, false);
$port = (int) substr(strrchr($endpoint, ':'), 1);
$proxy = pcntl_fork();
if ($proxy < 0) {
    throw new RuntimeException('Cannot start fault injector');
}
if ($proxy === 0) {
    $browser = stream_socket_accept($server, 10);
    $db = stream_socket_client('tcp://127.0.0.1:35432', timeout: 10);
    if ($browser === false || $db === false) {
        exit(2);
    }
    $buffer = '';
    $sawInsert = false;
    while (true) {
        $read = [$browser, $db];
        $w = $x = null;
        if (!stream_select($read, $w, $x, 12)) {
            exit(3);
        }
        foreach ($read as $r) {
            $chunk = fread($r, 65536);
            if ($chunk === false || $chunk === '') {
                exit(4);
            }
            if ($r === $browser) {
                sendAll($db, $chunk);
                continue;
            }
            $buffer .= $chunk;
            while (strlen($buffer) >= 5) {
                $len = 1 + unpack('Nlen', substr($buffer, 1, 4))['len'];
                if (strlen($buffer) < $len) {
                    break;
                }
                $frame = substr($buffer, 0, $len);
                $buffer = substr($buffer, $len);
                if ($frame[0] === 'C') {
                    $reply = substr($frame, 5);
                    $sawInsert = $sawInsert || str_starts_with($reply, 'INSERT');
                    if ($sawInsert && $reply === "COMMIT\0") {
                        fclose($browser);
                        fclose($db);
                        $unexpected = @stream_socket_accept($server, 2);
                        exit($unexpected === false ? 0 : 5);
                    }
                }
                sendAll($browser, $frame);
            }
        }
    }
}
fclose($server);
$worker = null;
$control = null;
try {
    $worker = runWorker($root, $runtime, $tree, "pgsql:host=127.0.0.1;port=$port;dbname=orm_test;sslmode=disable", 38192, 'fault');
    ready(38192);
    $initial = request(38192, 'a', 'read', 1);
    $uncertain = request(38192, 'a', 'write', 40001);
    $quarantined = request(38192, 'b', 'read', 1);
    $db = new PDO($direct, 'kc', getenv('LAB_OWNER_PASSWORD') ?: '');
    $rows = $db->query("SELECT COUNT(*) FROM runtime_rows WHERE tenant_id='a' AND id=40001")->fetchColumn();
    $outbox = $db->query("SELECT COUNT(*) FROM orm_outbox WHERE event_id='runtime:a:40001'")->fetchColumn();
    pcntl_waitpid($proxy, $proxyStatus);
    if (!pcntl_wifexited($proxyStatus) || pcntl_wexitstatus($proxyStatus) !== 0
        || $initial['status'] !== 200 || $initial['body']['marker'] !== 'a:1'
        || $uncertain['status'] !== 500 || !str_ends_with($uncertain['body']['marker'], 'CommitFailedException')
        || $uncertain['body']['published'] !== 0 || $uncertain['body']['transaction']
        || $quarantined['status'] !== 500 || !str_ends_with($quarantined['body']['marker'], 'ConnectionException')
        || $initial['body']['pid'] !== $quarantined['body']['pid'] || $rows !== 1 || $outbox !== 1) {
        throw new RuntimeException(json_encode(compact('initial','uncertain','quarantined','rows','outbox','proxyStatus'), JSON_THROW_ON_ERROR));
    }
    $worker = stopWorker($worker);
    $control = runWorker($root, $runtime, $tree, $direct, 38192, 'replacement');
    ready(38192);
    $recovery = request(38192, 'b', 'read', 1);
    if ($recovery['status'] !== 200 || $recovery['body']['marker'] !== 'b:1' || $recovery['body']['transaction'] || $recovery['body']['pid'] === $initial['body']['pid']) {
        throw new RuntimeException('An independent worker did not recover correctly.');
    }
    echo json_encode(['runtime' => $runtime, 'real_tcp_commit_reply_lost' => true, 'rows' => $rows, 'outbox' => $outbox, 'notification' => 0, 'automatic_reconnect_attempts' => 0, 'old_worker_rejected' => true, 'new_worker_tenant' => $recovery['body']['marker']], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    stopWorker($worker);
    stopWorker($control);
}
function sendAll($stream, string $bytes): void {
    while ($bytes !== '') {
        $n = fwrite($stream, $bytes);
        if (!$n) { exit(6); }
        $bytes = substr($bytes, $n);
    }
}
function runWorker(string $root, string $runtime, string $tree, string $dsn, int $port, string $label) {
    $log = "$root/../../runtime-evidence/active-$label.log";
    return proc_open(["$root/serve-active.sh", $runtime, $tree, (string) $port],
        [0 => ['file','/dev/null','r'], 1 => ['file',$log,'w'], 2 => ['file',$log,'a']],
        $pipes, $root, array_replace(getenv(), ['LAB_DSN_OVERRIDE' => $dsn, 'PGGSSENCMODE' => 'disable']));
}
function stopWorker($process): null {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    return null;
}
function ready(int $port): void {
    for ($i = 0; $i < 60; ++$i) {
        $socket = @stream_socket_client("tcp://127.0.0.1:$port", timeout: 0.5);
        if ($socket !== false) { fclose($socket); return; }
        usleep(100000);
    }
    throw new RuntimeException('Worker unavailable.');
}
function request(int $port, string $tenant, string $op, int $id): array {
    $ch = curl_init("http://127.0.0.1:$port/");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 5000,
        CURLOPT_HTTPHEADER => ["X-Lab-Tenant: $tenant", "X-Lab-Op: $op", "X-Lab-Id: $id"]]);
    $response = curl_exec($ch);
    return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => json_decode((string) $response, true, flags: JSON_THROW_ON_ERROR)];
}

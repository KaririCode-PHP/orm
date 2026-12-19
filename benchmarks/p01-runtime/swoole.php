<?php
require __DIR__ . '/App.php';

use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

$server = new Server('127.0.0.1', (int) getenv('LAB_HTTP_PORT'), SWOOLE_BASE);
$server->set(['worker_num' => 1, 'enable_coroutine' => false, 'log_level' => SWOOLE_LOG_WARNING]);
$app = null;
$server->on('workerStart', static function () use (&$app): void { $app = new RuntimeApp(); });
$server->on('request', static function (Request $req, Response $res) use (&$app): void {
    [$code, $body] = $app->handle($req->header['x-lab-op'] ?? 'read', $req->header['x-lab-tenant'] ?? 'a', (int) ($req->header['x-lab-id'] ?? 1));
    $res->status($code);
    $res->header('Content-Type', 'application/json');
    $res->end(json_encode($body, JSON_THROW_ON_ERROR));
});
$server->start();

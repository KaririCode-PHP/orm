<?php

declare(strict_types=1);

$db = new PDO(getenv('LAB_DSN'), 'kc', getenv('LAB_OWNER_PASSWORD') ?: '');
$n = (int) $argv[1];
$expected = [];
foreach ([[1000, 100], [100000, $n]] as [$offset, $count]) {
    for ($i = 0; $i < $count; ++$i) {
        if ($i % 20 < 2) {
            $tenant = $i % 2 === 0 ? 'a' : 'b';
            $expected[] = $tenant . ':' . ($offset + $i);
        }
    }
}
sort($expected, SORT_STRING);
$rows = $db->query('SELECT marker FROM runtime_rows WHERE id <> 1 ORDER BY marker')->fetchAll(PDO::FETCH_COLUMN);
$events = $db->query("SELECT substring(event_id from 9) AS id, payload->>'tenant' AS tenant, event_type FROM orm_outbox ORDER BY event_id")->fetchAll(PDO::FETCH_ASSOC);
$ids = array_column($events, 'id');
if ($rows !== $expected || $ids !== $expected) {
    throw new RuntimeException('Commit or outbox invariant failed.');
}
foreach ($events as $e) {
    if (!str_starts_with($e['id'], $e['tenant'] . ':') || $e['event_type'] !== 'runtime.placed') {
        throw new RuntimeException('Outbox payload does not match tenant or event type.');
    }
}
echo json_encode(['rows' => count($rows), 'outbox' => count($events), 'rolledBackRows' => 0, 'mismatchedPayloads' => 0], JSON_THROW_ON_ERROR), PHP_EOL;

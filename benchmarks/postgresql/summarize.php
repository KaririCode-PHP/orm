<?php

declare(strict_types=1);

/**
 * Summarize independent matched blocks, never pooled request samples.
 * Interval is intentionally withheld for the small smoke/pilot campaigns.
 */
function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    $m = intdiv(count($values), 2);

    return count($values) % 2 ? $values[$m] : ($values[$m - 1] + $values[$m]) / 2;
}

try {
    $path = $argv[1] ?? throw new InvalidArgumentException('Usage: php summarize.php evidence.jsonl [p99-SLO-ms]');
    $slo = (float) ($argv[2] ?? 25.0);
    if (!is_finite($slo) || $slo <= 0) {
        throw new InvalidArgumentException('SLO must be a positive finite time.');
    }
    $blocks = $manifest = [];
    foreach (new SplFileObject($path) as $line) {
        if (trim($line) === '') {
            continue;
        }
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($row['type'] === 'manifest') {
            if ($manifest !== []) {
                throw new RuntimeException('Use one configuration per JSONL file.');
            }
            $manifest = $row;
        } elseif ($row['type'] === 'load') {
            if (isset($blocks[$row['block']][$row['engine']])) {
                throw new RuntimeException('Duplicate block/engine.');
            }
            $blocks[$row['block']][$row['engine']] = $row['summary'];
        }
    }
    if (count($blocks) !== ($manifest['blocks'] ?? 0) || $blocks === []) {
        throw new RuntimeException('Missing matched blocks.');
    }
    $engines = ['pdo', 'kariri', 'doctrine', 'eloquent'];
    $out = [];
    foreach ($engines as $engine) {
        $samples = [];
        $violations = 0;
        foreach ($blocks as $b) {
            $sample = $b[$engine] ?? throw new RuntimeException('Incomplete matched block.');
            $samples[] = $sample;
            $violations += (int) (
                ($sample['statuses']['error'] ?? 0) !== 0 || $sample['dropped'] !== 0 || $sample['p99_ms'] === null
                || $sample['p99_ms'] > $slo || $sample['valid_per_second_within_window'] < $manifest['rate'] * 0.999
            );
        }
        $out[$engine] = [
            'median_p99_ms' => median(array_column($samples, 'p99_ms')),
            'median_p95_ms' => median(array_column($samples, 'p95_ms')),
            'median_queue_p99_ms' => median(array_column($samples, 'queue_p99_ms')),
            'median_valid_per_second' => median(array_column($samples, 'valid_per_second_within_window')),
            'blocks_failing_slo' => $violations,
        ];
    }
    mt_srand(9517);
    $contrasts = [];
    foreach (['doctrine','eloquent'] as $peer) {
        $ratios = [];
        foreach ($blocks as $b) {
            if ($b[$peer]['p99_ms'] <= 0 || $b['kariri']['p99_ms'] <= 0) {
                throw new RuntimeException('Invalid P99 ratio');
            }
            $ratios[] = 100 * ($b['kariri']['p99_ms'] / $b[$peer]['p99_ms'] - 1);
        }
        $interval = null;
        if (count($ratios) >= 12) {
            $boot = [];
            for ($i = 0; $i < 10000; ++$i) {
                $resample = [];
                for ($j = 0; $j < count($ratios); ++$j) {
                    $resample[] = $ratios[mt_rand(0, count($ratios) - 1)];
                }
                $boot[] = median($resample);
            }
            sort($boot, SORT_NUMERIC);
            $interval = [$boot[250], $boot[9749]];
        }
        $contrasts[$peer] = ['median_block_ratio_change_pct' => median($ratios), 'bootstrap_95_pct' => $interval];
    }
    echo json_encode(['manifest' => $manifest, 'blocks' => count($blocks), 'p99_slo_ms' => $slo,
        'engines' => $out, 'kariricode_vs_peer_p99' => $contrasts], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

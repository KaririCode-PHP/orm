<?php

declare(strict_types=1);

// KaririCode Devkit (kcode) installs the toolchain into .kcode/ and runs it
// with the configs committed at the root (ADR-017). Exact versions keep a
// gate result reproducible from the commit that produced it (§32).
return [
    // The lane orm-hydrate turns 1,000 rows per pass into entities through the
    // metadata registry and ReadonlyHydrator, reads every property and
    // extracts each entity back into a row, and `composer perf-cachegrind`
    // fails when it grows more than 1% (§13.4, E-078; ADR-022).
    'performance' => [
        'benchmarks' => [
            'orm-hydrate' => ['script' => 'tools/quality/lane-hydrate.php'],
        ],
        'modes' => ['opcache', 'jit'],
        'tolerance' => 0.01,
        'instruction_baseline' => 'tools/quality/devkit-instructions.json',
    ],
    'quality_profile' => 'kariricode',
    'root_configs' => true,
    'tools' => [
        'phpunit' => '11.5.56',
        'phpstan' => '2.3.7',
        'phpstan/phpstan-strict-rules' => '2.1.2',
        'phpstan/phpstan-phpunit' => '2.1.4',
        'psalm' => '6.19.1',
        'php-cs-fixer' => '3.95.27',
        'infection/infection' => '0.35.10',
        'tomasvotruba/cognitive-complexity' => '1.2.0',
    ],
];

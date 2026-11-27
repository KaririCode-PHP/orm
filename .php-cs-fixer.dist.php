<?php

declare(strict_types=1);

// KaririCode Spec V4.3.3 §29.1 "composer cs-check": PER Coding Style clean.
$finder = (new PhpCsFixer\Finder())
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->append([__FILE__, __DIR__ . '/devkit.php']);

return (new PhpCsFixer\Config())
    ->setRules(['@PER-CS2.0' => true])
    ->setFinder($finder);

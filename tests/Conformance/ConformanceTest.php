<?php

declare(strict_types=1);

use CodeMode\Testing\ConformanceCase;
use CodeMode\Testing\ConformanceCases;

// Rule 16.2: every case on every engine build. A case that cannot pass is a finding, not a skip.
$cases = [];
foreach (array_keys(engineVariants()) as $variant) {
    foreach (ConformanceCases::all() as $case) {
        $cases["{$variant} / {$case->name}"] = [$variant, $case];
    }
}

it('passes the conformance case', function (string $variant, ConformanceCase $case) {
    expect($case->check(fn () => runner($variant)))->toBe([]);
})->with($cases);

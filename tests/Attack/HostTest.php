<?php

declare(strict_types=1);

// Claims 3 and 4 on the host side: a hostile program cannot exhaust the PHP host or its deadline.

require_once __DIR__.'/fixtures/helpers.php';

it('[high] does not exhaust a 128M PHP host when a program sends a 4 MB call line', function (string $variant) {
    // A plain decode of [[1],[1],...] needs about 230 MB of PHP arrays.
    $r = runInChildPhp($variant, "await tools.text({ t: 'ok', a: new Array(1e6).fill([1]) }); return 'done';", '128M');

    expect($r['out'])->not->toContain('Allowed memory size')->and($r['exit'])->toBe(0);
})->with(attackVariants());

it('[high] caps the results that wait in the host outbox while the program does not read them', function (string $variant) {
    // 50 calls before the first await: 50 x 3 MB of results would queue in the host.
    $source = 'const ps = []; for (let i = 0; i < 50; i++) ps.push(tools.big({ n: 3e6 })); return (await Promise.all(ps)).length;';
    $r = runInChildPhp($variant, $source, '256M', ['timeoutMs' => 20_000]);

    expect($r['out'])->not->toContain('Allowed memory size')->and($r['exit'])->toBe(0);
})->with(attackVariants());

it('[medium] survives a deep tool result: PHP frees it one level at a time', function (string $variant, string $arguments, array $expect, bool $ignoreArgs) {
    // PHP frees a nested value recursively in C: 300000 levels overflow the C stack (SIGSEGV)
    // when the host drops the result, or frees the exception of a result that is not JSON data.
    $r = runInChildPhp($variant, "await tools.nested({$arguments}); return 1;", '1G', ['timeoutMs' => 60_000], 120, $ignoreArgs);
    $lines = array_values(array_filter(explode("\n", $r['out'])));

    expect($r['signal'])->toBeNull('PHP died by a signal: '.$r['out'])
        ->and($r['exit'])->toBe(0, $r['out'])
        ->and(end($lines))->toBe('DONE', $r['out'])
        ->and(array_intersect_key(json_decode($lines[0], true) ?? [], $expect))->toBe($expect, $r['out']);
})->with(attackVariants())->with([
    'lists' => ['{ depth: 300000 }', ['error' => 'limit', 'message' => 'Depth limit exceeded: a value can nest at most 500 levels.']],
    'keyed arrays' => ['{ depth: 300000, kind: "assoc" }', ['error' => 'limit']],
    'stdClass' => ['{ depth: 300000, kind: "stdClass" }', ['error' => 'limit']],
    'chain of objects' => ['{ depth: 300000, kind: "objects" }', ['throw' => 'InvalidArgumentException']],
    'NAN beside a deep list' => ['{ depth: 300000, beside: "NAN" }', ['throw' => 'InvalidArgumentException']],
    'an object beside a deep list' => ['{ depth: 300000, beside: "object" }', ['throw' => 'InvalidArgumentException']],
])->with(['exception_ignore_args=0' => false, 'exception_ignore_args=1' => true]);

it('[low] takes deeply nested tool arguments within the depth cap', function (string $variant) {
    $result = runner($variant)->run("let o = 1; for (let i = 0; i < 70; i++) o = { o }; return await tools.echo({ o }) ? 'ok' : 'no';", attackBridge());

    expect($result->json)->toBe('"ok"');
})->with(attackVariants());

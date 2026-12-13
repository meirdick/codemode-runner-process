<?php

declare(strict_types=1);

// Claims 1 and 3 for the Rust engine: limits inside the binary, seccomp.

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\Process\ProcessRunner;
use CodeMode\RunnerFault;

require_once __DIR__.'/fixtures/helpers.php';

it('[high] counts memory that the engine uses outside the QuickJS heap (call arguments in serde)', function (string $variant) {
    // 19 MB of JSON in QuickJS would become a serde_json Value tree of several 100 MB.
    $source = 'await tools.echo({ a: new Array(1e6).fill({ a: { b: { c: 1 } } }) }); return 1;';
    $result = runner($variant)->run($source, attackBridge());

    expect($result->ok)->toBeFalse()->and($result->error->type)->toBe(ErrorType::Limit);
})->with(attackVariants());

it('[high] keeps live memory under maxMemoryBytes when the program churns odd-size allocations', function (string $variant) {
    // A counting allocator that releases round_size(size) for a reservation of size would let 20 MB live under 16 MB.
    $source = "const a = 'x'.repeat(10e6); for (let i = 0; i < 2.5e6; i++) { const s = 'x'.repeat(520 + (i & 15)); } const b = 'y'.repeat(10e6); return a.length + b.length;";
    $result = runner($variant)->run($source, attackBridge(), new Limits(timeoutMs: 20_000, maxMemoryBytes: 16_777_216));

    expect($result->ok)->toBeFalse()->and($result->error?->type)->toBe(ErrorType::Limit);
})->with(attackVariants());

it('[high] gives U+FFFD for a lone surrogate in tool arguments (rule 5.6)', function (string $variant) {
    $result = runner($variant)->run("return await tools.echo({ s: 'a\\uD800b' });", attackBridge());

    expect($result->json)->toBe("{\"s\":\"a\u{FFFD}b\"}");
})->with(attackVariants());

it('[medium] refuses to run a program when the seccomp filter cannot be applied', function () {
    if (! is_executable('/usr/bin/systemd-run') || ! is_dir('/run/user/'.posix_geteuid())) {
        $this->markTestSkipped('needs systemd-run --user');
    }
    $runner = new ProcessRunner(binary: dirname(__DIR__).'/fixtures/seccomp-blocked-engine.sh');

    try {
        $runner->run('return 1;', attackBridge());
        $this->fail('The engine ran a program without seccomp.');
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->not->toBe(RunnerFault::Lost);
    }
});

it('[low] stops Array.prototype.join at the deadline inside the engine', function (string $variant) {
    $result = runner($variant)->run("return new Array(2 ** 32 - 1).join('').length;", attackBridge(), new Limits(timeoutMs: 1_000));

    // The interrupt handler never runs inside join; the engine's watchdog writes done, the host kills nothing.
    expect($result->error?->type)->toBe(ErrorType::Limit)
        ->and($result->stats['watchdog'] ?? null)->toBe(1)
        ->and($result->durationMs)->toBeLessThan(2_000.0);
})->with(attackVariants());

<?php

declare(strict_types=1);

// ProcessRunnerFactory (rules 12.13, 14.6, 14.9).

use CodeMode\Process\ProcessRunner;
use CodeMode\Process\ProcessRunnerFactory;
use CodeMode\Testing\FakeBridge;

it('builds the runner from a config block', function () {
    $runner = (new ProcessRunnerFactory)->make(['driver' => 'process', 'start_timeout_ms' => '2000', 'binary' => engineVariants()['musl']]);

    expect($runner)->toBeInstanceOf(ProcessRunner::class)
        ->and($runner->binary())->toBe(engineVariants()['musl'])
        ->and($runner->run('return 2;', new FakeBridge)->json)->toBe('2');
});

it('uses bin/codemode-engine of the package without a binary key', function () {
    expect((new ProcessRunnerFactory)->make(['driver' => 'process'])->binary())->toBe(ProcessRunner::defaultBinary());
});

it('takes null as the default of each key, as an absent key (F19)', function () {
    $runner = (new ProcessRunnerFactory)->make(['driver' => null, 'start_timeout_ms' => null, 'binary' => null]);

    expect($runner->binary())->toBe(ProcessRunner::defaultBinary())
        ->and((fn () => $this->startTimeoutMs)->call($runner))->toBe(5_000);
});

it('refuses an unknown key, also the removed keys of version 0', function (string $key) {
    expect(fn () => (new ProcessRunnerFactory)->make(['driver' => 'process', $key => true]))
        ->toThrow(InvalidArgumentException::class, "Unknown key \"{$key}\"");
})->with(['engine', 'bwrap', 'grace_ms', 'lifetime', 'mode', 'connect_timeout_ms', 'workingDirectory', 'typo']);

it('refuses a bad value', function (array $block) {
    expect(fn () => (new ProcessRunnerFactory)->make($block))->toThrow(InvalidArgumentException::class);
})->with([
    'driver' => [['driver' => 'workerd']],
    'start_timeout_ms zero' => [['start_timeout_ms' => 0]],
    'start_timeout_ms text' => [['start_timeout_ms' => 'soon']],
    'binary empty' => [['binary' => '']],
    'binary array' => [['binary' => ['x']]],
]);

it('declares the driver in composer.json for the Laravel manager', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

    expect($composer['extra']['laravel']['codemode-runners'])->toBe(['process' => ProcessRunnerFactory::class])
        ->and($composer['require'])->toBe(['php' => '^8.2', 'ext-ctype' => '*', 'codemode/codemode' => '^0.2.0'])
        ->and($composer['bin'])->toBe(['bin/codemode-engine-install']);
});

// A relative path would name another file in each working directory: artisan
// runs in the app root, a web request in public/. So only an absolute path.
it('refuses a binary path that is not absolute as misconfigured, also when the file is in the current directory', function (string $binary) {
    $cwd = getcwd();
    chdir(dirname(__DIR__, 2));
    try {
        $e = null;
        try {
            (new ProcessRunnerFactory)->make(['driver' => 'process', 'binary' => $binary]);
        } catch (CodeMode\Exceptions\RunnerUnavailable $e) {
        }
    } finally {
        chdir($cwd);
    }

    expect($e)->not->toBeNull()
        ->and($e->reason)->toBe(CodeMode\RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('must be an absolute path')
        ->and($e->getMessage())->toContain($binary)
        ->and($e->getMessage())->toContain('CODEMODE_PROCESS_BINARY');
})->with(['bin/codemode-engine-musl', './bin/codemode-engine-musl', '~/codemode-engine']);

it('refuses a relative binary path in run() too, also when the file is there', function () {
    $cwd = getcwd();
    chdir(dirname(__DIR__, 2));
    try {
        $e = null;
        try {
            (new ProcessRunner(binary: 'bin/codemode-engine-musl'))->run('return 1;', new FakeBridge);
        } catch (CodeMode\Exceptions\RunnerUnavailable $e) {
        }
    } finally {
        chdir($cwd);
    }

    expect($e?->reason)->toBe(CodeMode\RunnerFault::Misconfigured)
        ->and($e?->getMessage())->toContain('must be an absolute path');
});

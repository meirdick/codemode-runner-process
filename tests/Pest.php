<?php

declare(strict_types=1);

use CodeMode\Process\ProcessRunner;

// No test child may leave a core: a core can hold tool results (packages/codemode/README.md).
CodeMode\NoCoreDump::apply();

/**
 * The engine builds of this package. Each one runs the full conformance
 * suite and the attack suite. A build that is missing fails its tests: build
 * it with engine-rust/build.sh (see README.md).
 *
 * @return array<string, string> variant => binary
 */
function engineVariants(): array
{
    $bin = dirname(__DIR__).'/bin';

    return [
        'glibc' => $bin.'/codemode-engine',
        'musl' => $bin.'/codemode-engine-musl',
    ];
}

function runner(string $variant = 'glibc', int $startTimeoutMs = 5_000): ProcessRunner
{
    return new ProcessRunner(binary: engineVariants()[$variant], startTimeoutMs: $startTimeoutMs);
}

/**
 * The path of a fake engine script in tests/fixtures. Not named fixture():
 * Pest 4 declares a global fixture() of its own.
 */
function fakeEngine(string $name): string
{
    return __DIR__.'/fixtures/'.$name;
}

/**
 * Run a node script of engine-rust/tests with TZ=UTC and LANG=en_US.UTF-8 (rule 1.3) and return
 * its stdout. node is a test dependency of this package: the Intl and date tests compare with it.
 *
 * @param  list<string>  $arguments
 */
function nodeScript(string $script, array $arguments = []): string
{
    $command = ['node', dirname(__DIR__).'/engine-rust/tests/'.$script, ...$arguments];
    $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['TZ' => 'UTC', 'LANG' => 'en_US.UTF-8', 'PATH' => (string) getenv('PATH')]);
    if (! is_resource($proc)) {
        throw new RuntimeException('node did not start.');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    if ($exit !== 0) {
        throw new RuntimeException("node {$script} failed ({$exit}): {$out}{$err}");
    }

    return (string) $out;
}

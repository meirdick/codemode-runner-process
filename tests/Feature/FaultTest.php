<?php

declare(strict_types=1);

// Section 11: runner faults. Fake engines (tests/fixtures/fake.py) break the protocol on purpose.

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\Process\ProcessRunner;
use CodeMode\RunnerFault;
use CodeMode\Testing\FakeBridge;

function fault(Closure $run): RunnerUnavailable
{
    try {
        $run();
    } catch (RunnerUnavailable $e) {
        return $e;
    }

    throw new RuntimeException('The run did not throw RunnerUnavailable.');
}

function echoBridge(): FakeBridge
{
    return new FakeBridge(['echo' => fn (array $a) => $a, 'slow' => function (array $a) {
        usleep(($a['ms'] ?? 100) * 1000);

        return 'slow';
    }]);
}

it('gives not_installed that names the install script when the binary is missing', function () {
    $e = fault(fn () => (new ProcessRunner(binary: '/nonexistent/codemode-engine'))->run('return 1;', new FakeBridge));

    expect($e->runner)->toBe('process')
        ->and($e->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->toolCalls)->toBe(0)
        ->and($e->getMessage())->toContain('vendor/bin/codemode-engine-install');
});

it('names the Laravel install command, and for a path in vendor/ the deploy step, when the engine is missing', function () {
    $vendor = fault(fn () => (new ProcessRunner(binary: '/nonexistent/app/vendor/codemode/runner-process/bin/codemode-engine'))->run('return 1;', new FakeBridge));
    $other = fault(fn () => (new ProcessRunner(binary: '/nonexistent/codemode-engine'))->run('return 1;', new FakeBridge));

    expect($vendor->getMessage())->toContain('php artisan codemode:install process --no-interaction')
        ->and($vendor->getMessage())->toContain('after each composer install')
        ->and($other->getMessage())->toContain('php artisan codemode:install process --no-interaction')
        ->and($other->getMessage())->not->toContain('composer install');
});

it('says that the engine file is there and is not executable, with the fix', function () {
    $dir = sys_get_temp_dir().'/codemode-noexec-'.bin2hex(random_bytes(4));
    mkdir($dir, 0o700);
    copy(engineVariants()['musl'], "{$dir}/codemode-engine");
    chmod("{$dir}/codemode-engine", 0o644);
    try {
        $e = fault(fn () => (new ProcessRunner(binary: "{$dir}/codemode-engine"))->run('return 1;', new FakeBridge));
    } finally {
        unlink("{$dir}/codemode-engine");
        rmdir($dir);
    }

    expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain("the engine at {$dir}/codemode-engine is not executable")
        ->and($e->getMessage())->not->toContain('no engine at')
        ->and($e->getMessage())->toContain("chmod 755 {$dir}/codemode-engine");
});

it('gives misconfigured that names the install script for an engine of another protocol (rule 12.4)', function () {
    $bridge = echoBridge();
    $e = fault(fn () => (new ProcessRunner(binary: fakeEngine('fake-protocol-1')))->run('return 1;', $bridge));

    expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('protocol 1')
        ->and($e->getMessage())->toContain('vendor/bin/codemode-engine-install')
        ->and($bridge->calls)->toBe([]);
});

it('gives misconfigured when the engine refuses the protocol of the host on stderr', function () {
    $e = fault(fn () => (new ProcessRunner(binary: fakeEngine('fake-stderr-mismatch')))->run('return 1;', new FakeBridge));

    expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('protocol mismatch')
        ->and($e->getMessage())->toContain('vendor/bin/codemode-engine-install');
});

it('refuses an engine that reports no seccomp layer, before any tool call', function () {
    $bridge = echoBridge();
    $e = fault(fn () => (new ProcessRunner(binary: fakeEngine('fake-no-seccomp')))->run('return 1;', $bridge));

    expect($e->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('without its seccomp layer')
        ->and($bridge->calls)->toBe([]);
});

it('gives misconfigured when the engine ends before the program starts', function () {
    $e = fault(fn () => (new ProcessRunner(binary: fakeEngine('fake-done-before-ready')))->run('return 1;', new FakeBridge));

    expect($e->reason)->toBe(RunnerFault::Misconfigured)->and($e->getMessage())->toContain('no harness');
});

it('gives unreachable when the engine does not start the program within start_timeout_ms', function () {
    $started = hrtime(true);
    $e = fault(fn () => (new ProcessRunner(binary: fakeEngine('fake-silent'), startTimeoutMs: 200))->run('return 1;', new FakeBridge));
    $ms = (hrtime(true) - $started) / 1e6;

    // Two attempts of 200 ms (rule 11.4), and the kills.
    expect($e->reason)->toBe(RunnerFault::Unreachable)
        ->and($e->getMessage())->toContain('start_timeout_ms')
        ->and($ms)->toBeLessThan(2_000.0);
});

it('gives unreachable for an engine that stops before ready', function () {
    $e = fault(fn () => (new ProcessRunner(binary: '/usr/bin/false'))->run('return 1;', new FakeBridge));

    expect($e->reason)->toBe(RunnerFault::Unreachable)->and($e->getMessage())->toContain('before it started the program');
});

it('retries a start fault once (rule 11.4)', function () {
    if (file_exists('/tmp/codemode-flaky-'.getmypid())) {
        unlink('/tmp/codemode-flaky-'.getmypid());
    }
    $result = (new ProcessRunner(binary: fakeEngine('fake-flaky')))->run('return 1;', new FakeBridge);

    expect($result->ok)->toBeTrue()->and(file_exists('/tmp/codemode-flaky-'.getmypid()))->toBeFalse();
});

it('gives lost with the calls that ran when the engine dies after the program started (rule 11.3)', function () {
    $bridge = echoBridge();
    $e = fault(fn () => (new ProcessRunner(binary: fakeEngine('fake-crash-after-call')))->run('return 1;', $bridge));

    expect($e->reason)->toBe(RunnerFault::Lost)
        ->and($e->toolCalls)->toBe(1)
        ->and(count($bridge->calls))->toBe(1)
        ->and($e->getMessage())->toContain('signal 9');
});

it('gives limit for a death by the CPU rlimit of this run', function () {
    $result = (new ProcessRunner(binary: fakeEngine('fake-sigxcpu')))->run('return 1;', new FakeBridge, new Limits(timeoutMs: 1000));

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Time limit exceeded: the run took more than 1000 ms.');
});

it('gives lost, not limit, for a SIGXCPU that another process sends (F09)', function (string $variant) {
    // The CPU rlimit of the engine sends SIGXCPU from the kernel. A kill(SIGXCPU) of another
    // process is no limit of this run (rule 11.3). The tool call runs while the engine waits.
    // The engine is a child of this PHP process; /proc/<pid>/exe is closed (PR_SET_DUMPABLE 0), so
    // the test finds it by its parent and its name in /proc/<pid>/stat.
    $bridge = new FakeBridge(['poke' => function () {
        foreach (glob('/proc/[0-9]*') ?: [] as $dir) {
            $stat = @file_get_contents($dir.'/stat');
            if (! is_string($stat) || ! str_contains($stat, '(codemode-engin')) {
                continue;
            }
            if ((int) explode(' ', substr($stat, strrpos($stat, ')') + 2))[1] === getmypid()) {
                posix_kill((int) basename($dir), 24); // SIGXCPU
            }
        }

        return 1;
    }]);
    $e = fault(fn () => runner($variant)->run('await tools.poke({}); for (;;) {}', $bridge, new Limits(timeoutMs: 5_000)));

    expect($e->reason)->toBe(RunnerFault::Lost)
        ->and($e->getMessage())->toContain('exit code 70')
        ->and($e->getMessage())->toContain('SIGXCPU from another process');
})->with(['glibc', 'musl']);

it('gives limit for a death by memory of this run', function () {
    $result = (new ProcessRunner(binary: fakeEngine('fake-oom')))->run('return 1;', new FakeBridge, new Limits(maxMemoryBytes: 1_000_000));

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Memory limit exceeded: a run can use at most 1000000 bytes.');
});

it('kills an engine that does not stop at the deadline and gives limit within timeoutMs + 1000 ms (rule 8.3)', function () {
    $result = (new ProcessRunner(binary: fakeEngine('fake-hang')))->run('return 1;', new FakeBridge, new Limits(timeoutMs: 300));

    expect($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toContain('300 ms')
        ->and($result->durationMs)->toBeLessThan(1300.0);
});

it('runs no tool call after the deadline, whatever the engine sends', function () {
    // 20 calls of 100 ms in one write; timeoutMs 300.
    $bridge = echoBridge();
    $result = (new ProcessRunner(binary: fakeEngine('fake-burst')))->run('return 1;', $bridge, new Limits(timeoutMs: 300));

    expect($result->error?->type)->toBe(ErrorType::Limit)
        ->and(count($bridge->calls))->toBeLessThanOrEqual(4)
        ->and($result->durationMs)->toBeLessThan(900.0);
});

it('refuses a working directory that other users can write', function () {
    $dir = sys_get_temp_dir().'/codemode-test-'.bin2hex(random_bytes(4));
    mkdir($dir);
    chmod($dir, 0o777);
    try {
        $e = fault(fn () => (new ProcessRunner(binary: engineVariants()['glibc'], workingDirectory: $dir))->run('return 1;', new FakeBridge));
        expect($e->reason)->toBe(RunnerFault::Misconfigured);
    } finally {
        rmdir($dir);
    }
});

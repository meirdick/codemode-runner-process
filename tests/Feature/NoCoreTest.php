<?php

declare(strict_types=1);

// No core dump of the engine or of the --inbox relay, from the start of main. A core is a copy of
// the process memory, and that memory can hold tool results. A process with PR_SET_DUMPABLE 0
// makes no core, and the kernel gives its /proc/<pid> files to root. So the test reads the owner
// of /proc/<pid>/environ at three points: before the run message, during a tool call, and in a
// busy program. Nothing here sends a signal that can make a core: the end is SIGKILL.

use CodeMode\Limits;
use CodeMode\Process\Exchange;
use CodeMode\RunInputs;

/** The owner of /proc/<pid>/environ, or null when the process is gone. */
function procOwner(int $pid): ?int
{
    clearstatcache();
    $owner = @fileowner("/proc/{$pid}/environ");

    return $owner === false ? null : $owner;
}

/** Wait up to $seconds until the owner is root. Returns the last owner that was read. */
function waitRootOwner(int $pid, float $seconds = 3.0): ?int
{
    $until = microtime(true) + $seconds;
    do {
        $owner = procOwner($pid);
        if ($owner === 0 || $owner === null) {
            return $owner;
        }
        usleep(10_000);
    } while (microtime(true) < $until);

    return $owner;
}

/** The pid of the first child of $parent, waiting up to $seconds for it. */
function childPid(int $parent, float $seconds = 3.0): ?int
{
    $until = microtime(true) + $seconds;
    do {
        foreach (glob('/proc/[0-9]*') ?: [] as $dir) {
            $stat = @file_get_contents($dir.'/stat');
            if (is_string($stat) && (int) explode(' ', substr($stat, strrpos($stat, ')') + 2))[1] === $parent) {
                return (int) basename($dir);
            }
        }
        usleep(10_000);
    } while (microtime(true) < $until);

    return null;
}

/** Read engine lines until one has type $type. Returns the decoded line, or null after $seconds. */
function engineLine($stdout, string $type, float $seconds = 5.0): ?array
{
    static $buffers = [];
    $key = (int) $stdout;
    $buffers[$key] ??= '';
    $until = microtime(true) + $seconds;
    while (true) {
        while (($at = strpos($buffers[$key], "\n")) !== false) {
            $line = json_decode(substr($buffers[$key], 0, $at), true);
            $buffers[$key] = substr($buffers[$key], $at + 1);
            if (is_array($line) && ($line['t'] ?? null) === $type) {
                return $line;
            }
        }
        $left = $until - microtime(true);
        if ($left <= 0) {
            return null;
        }
        $read = [$stdout];
        $write = $except = [];
        if (@stream_select($read, $write, $except, 0, (int) min(200_000, $left * 1e6)) > 0) {
            $chunk = fread($stdout, 65_536);
            if ($chunk === '' || $chunk === false) {
                return null;
            }
            $buffers[$key] .= $chunk;
        }
    }
}

it('makes the engine and the --inbox relay not dumpable before the run message, during a tool call and in a busy program', function (string $variant, string $transport) {
    $dir = sys_get_temp_dir().'/codemode-nocore-'.bin2hex(random_bytes(4));
    mkdir($dir, 0o700);
    $args = match ($transport) {
        'stdin' => [],
        'input' => ['--input', $dir.'/in'],
        'inbox' => ['--inbox', $dir.'/'],
    };
    if ($transport === 'input') {
        // A FIFO: the engine waits in open() until the test writes, so there is a point before the run message.
        expect(posix_mkfifo($dir.'/in', 0o600))->toBeTrue();
    }
    $proc = proc_open([engineVariants()[$variant], ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, []);
    $pid = proc_get_status($proc)['pid'];
    stream_set_blocking($pipes[1], false);
    $fifo = null;
    $owners = [];
    try {
        // The engine; with --inbox the process that PHP started is the relay and the engine is its child.
        $engine = $transport === 'inbox' ? childPid($pid) : $pid;
        expect($engine)->not->toBeNull('no engine process');
        $look = function (string $point) use ($transport, $pid, $engine, &$owners): void {
            $owners[$point.' engine'] = waitRootOwner($engine);
            if ($transport === 'inbox') {
                $owners[$point.' relay'] = waitRootOwner($pid);
            }
        };

        $look('before the run message');

        $message = Exchange::runMessage(bin2hex(random_bytes(16)), 'await tools.wait({}); while (true) {}', ['wait'], new Limits(timeoutMs: 10_000), new RunInputs(0, 1), 4_194_304);
        $send = function (string $line, int $n) use ($transport, $pipes, $dir, &$fifo): void {
            match ($transport) {
                'stdin' => fwrite($pipes[0], $line),
                'input' => fwrite($fifo ??= fopen($dir.'/in', 'w'), $line),
                'inbox' => file_put_contents("{$dir}/{$n}.in", $line),
            };
        };
        $send($message, 0);
        $call = engineLine($pipes[1], 'call');
        expect($call['name'] ?? null)->toBe('wait');
        $look('during a tool call');

        $send('{"t":"result","id":'.$call['id'].',"ok":true,"value":1}'."\n", 1);
        usleep(100_000);
        expect(engineLine($pipes[1], 'done', 0.2))->toBeNull();
        $look('in a busy program');
    } finally {
        // SIGKILL makes no core. The engine of --inbox dies with the relay (PR_SET_PDEATHSIG).
        proc_terminate($proc, 9);
        if (is_resource($fifo)) {
            fclose($fifo);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($proc);
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }

    expect($owners)->toBe(array_map(fn () => 0, $owners))
        ->and(count($owners))->toBe($transport === 'inbox' ? 6 : 3)
        ->and(posix_geteuid())->not->toBe(0, 'run this test as a user that is not root: root owns every /proc file');
})->with(['glibc', 'musl'])->with(['stdin', 'input', 'inbox']);

it('gives each child of the test run a core limit of 1 byte (node, php, the fake engines)', function () {
    // tests/Pest.php calls NoCoreDump::apply(): the helpers that start node and php inherit the limit.
    $proc = proc_open(['cat', '/proc/self/limits'], [1 => ['pipe', 'w']], $pipes);
    $limits = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);

    expect(preg_match('/^Max core file size\s+(\S+)/m', $limits, $m))->toBe(1, $limits)
        ->and($m[1])->toBe('1');
})->skip(! is_file('/proc/self/limits'), 'needs Linux /proc');

it('ends a sandboxed engine on SIGSEGV', function (string $variant) {
    // Rust installs a SIGSEGV handler for its stack guard. On a fault it is not for, the handler
    // resets the signal to its default and returns. The seccomp filter blocks rt_sigaction, so
    // the reset failed and the engine lived on: a real memory fault would repeat until the CPU
    // limit. sandbox::enter() now sets SIGSEGV and SIGBUS to the default before the filter. The
    // engine is not dumpable (the test above), so the signal makes no core.
    $proc = proc_open([engineVariants()[$variant]], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir(), []);
    $pid = proc_get_status($proc)['pid'];
    stream_set_blocking($pipes[1], false);
    try {
        fwrite($pipes[0], Exchange::runMessage(bin2hex(random_bytes(16)), 'await tools.wait({}); while (true) {}', ['wait'], new Limits(timeoutMs: 10_000), new RunInputs(0, 1), 4_194_304));
        $call = engineLine($pipes[1], 'call');
        expect($call['name'] ?? null)->toBe('wait')
            ->and(waitRootOwner($pid))->toBe(0, 'the engine must not be dumpable before the signal');
        fwrite($pipes[0], '{"t":"result","id":'.$call['id'].',"ok":true,"value":1}'."\n");
        usleep(100_000);
        posix_kill($pid, SIGSEGV);
        $until = microtime(true) + 3;
        do {
            $status = proc_get_status($proc);
            usleep(20_000);
        } while ($status['running'] && microtime(true) < $until);
    } finally {
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($proc);
    }

    expect($status['running'])->toBeFalse('the engine still runs after SIGSEGV')
        ->and($status['signaled'])->toBeTrue()
        ->and($status['termsig'])->toBe(SIGSEGV);
})->with(['glibc', 'musl']);

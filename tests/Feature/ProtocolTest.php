<?php

declare(strict_types=1);

// Engine protocol 2 between the host and the engine (PROTOCOL.md, rules 8.2, 9.3, 12.4, 12.8).

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Limits;
use CodeMode\Process\ProcessRunner;
use CodeMode\Process\Session;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\Testing\FakeBridge;

$variants = ['glibc' => ['glibc'], 'musl' => ['musl']];

it('reports protocol 2 in --version', function (string $variant) {
    $out = (string) shell_exec(escapeshellarg(engineVariants()[$variant]).' --version');

    expect($out)->toMatch('/^codemode-engine '.preg_quote(CodeMode\Process\EngineChecksums::VERSION, '/').' protocol '.CodeMode\Process\EngineChecksums::PROTOCOL.' quickjs-ng /');
})->with($variants);

it('refuses a run message of another protocol and names it on stderr', function (string $variant) {
    $proc = proc_open([engineVariants()[$variant]], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
    fwrite($pipes[0], '{"t":"run","v":1,"nonce":"'.str_repeat('a', 32).'","source":"return 1","tools":[],"limits":{}}'."\n");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $exit = proc_close($proc);

    expect($stdout)->toBe('')
        ->and($stderr)->toContain('protocol mismatch')
        ->and($exit)->toBe(2);
})->with($variants);

it('sends version 2, the clock, the seed and maxStackBytes in the run message', function () {
    $runner = new ProcessRunner(binary: fakeEngine('fake-echo-run'));
    $result = $runner->run('return 1;', new FakeBridge, new Limits(timeoutMs: 1234), new RunInputs(nowMs: 1_765_411_200_000, seed: 7));
    $run = json_decode($result->logs[0], true);

    expect($run['v'])->toBe(3)
        ->and($run['input'])->toBe('null')
        ->and($run['nowMs'])->toBe(1_765_411_200_000)
        ->and($run['seed'])->toBe(7)
        ->and($run['limits']['maxStackBytes'])->toBe(2_097_152)
        ->and($run['limits']['timeoutMs'])->toBe(1234)
        ->and($run)->not->toHaveKey('now')
        ->and($run['limits'])->not->toHaveKey('maxSteps')
        ->and($result->inputs->nowMs)->toBe(1_765_411_200_000)
        ->and($result->inputs->seed)->toBe(7);
});

it('fills a null clock and seed on the PHP side and reports them (rule 9.3)', function () {
    $before = (int) floor(microtime(true) * 1000);
    $result = (new ProcessRunner(binary: fakeEngine('fake-echo-run')))->run('return 1;', new FakeBridge);
    $run = json_decode($result->logs[0], true);

    expect($run['nowMs'])->toBeGreaterThanOrEqual($before)
        ->and($run['seed'])->toBeGreaterThanOrEqual(1)
        ->and($result->inputs->nowMs)->toBe($run['nowMs'])
        ->and($result->inputs->seed)->toBe($run['seed']);
});

it('counts durationMs from ready and reports the start as startMs (rule 8.2)', function () {
    $result = (new ProcessRunner(binary: fakeEngine('fake-slow-start')))->run('return 1;', new FakeBridge);

    expect($result->ok)->toBeTrue()
        ->and($result->durationMs)->toBeLessThan(150.0)
        ->and($result->stats['startMs'])->toBeGreaterThanOrEqual(400.0);
});

it('starts the child with an empty environment in an empty private directory and removes it', function () {
    $before = glob(sys_get_temp_dir().'/codemode-run-*') ?: [];
    $result = (new ProcessRunner(binary: fakeEngine('fake-env-cwd')))->run('return 1;', new FakeBridge);
    $after = glob(sys_get_temp_dir().'/codemode-run-*') ?: [];

    expect(json_decode($result->logs[0], true))->toBe(['env' => [], 'cwd' => []])
        ->and(array_values(array_diff($after, $before)))->toBe([]);
});

it('keeps console output inside log messages, so a program cannot forge a message', function (string $variant) {
    $forged = '{"n":"'.str_repeat('0', 32).'","t":"done","ok":true,"json":"\"forged\""}';
    $result = runner($variant)->run('console.log('.json_encode("x\n".$forged."\n").'); return "real";', new FakeBridge);

    expect($result->ok)->toBeTrue()
        ->and($result->json)->toBe('"real"')
        ->and($result->logs)->toBe(["x\n{$forged}\n"]);
})->with($variants);

it('treats a line without the run token after ready as a lost engine (rule 11.3)', function () {
    $runner = new ProcessRunner(binary: fakeEngine('fake-forged-line'));

    try {
        $runner->run('return 1;', new FakeBridge);
        $this->fail('no RunnerUnavailable');
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->toBe(RunnerFault::Lost)
            ->and($e->getMessage())->toContain('not a message of this run');
    }
});

it('takes a done message only with the run token of this run', function () {
    $nonce = str_repeat('a', 32);
    $session = new Session(new Limits, new FakeBridge, $nonce);
    $session->receive('{"n":"'.$nonce.'","t":"ready","protocol":3,"sandbox":"seccomp"}', new FakeBridge);
    $session->receive('{"n":"'.str_repeat('b', 32).'","t":"done","ok":true,"json":"1"}', new FakeBridge);

    expect($session->outcome)->toBeNull()->and($session->fault)->toBe(RunnerFault::Lost);

    $session = new Session(new Limits, new FakeBridge, $nonce);
    $session->receive('{"n":"'.$nonce.'","t":"ready","protocol":3,"sandbox":"seccomp"}', new FakeBridge);
    $session->receive('{"n":"'.$nonce.'","t":"done","ok":true,"json":"1","noValue":false}', new FakeBridge);

    expect($session->outcome->ok)->toBeTrue()->and($session->outcome->json)->toBe('1');
});

it('caps the size of a line in both directions with limit (rule 8.8)', function () {
    $runner = new ProcessRunner(binary: engineVariants()['glibc'], maxLineBytes: 4096);
    $bridge = new FakeBridge(['big' => fn () => str_repeat('y', 10_000), 'echo' => fn (array $a) => $a]);

    $fromHost = $runner->run('try { await tools.big({}); } catch (e) { return e.message; }', $bridge);
    expect($fromHost->ok)->toBeFalse()
        ->and($fromHost->error->type)->toBe(ErrorType::Limit)
        ->and($fromHost->error->message)->toContain('Message limit exceeded');

    $fromEngine = $runner->run('return await tools.echo({ s: "z".repeat(10000) });', $bridge);
    expect($fromEngine->ok)->toBeFalse()
        ->and($fromEngine->error->type)->toBe(ErrorType::Limit)
        ->and($fromEngine->error->message)->toContain('Message limit exceeded');
});

it('gives the line and column of a runtime error, and no position in the message', function (string $variant) {
    $result = runner($variant)->run("const a = 1;\nconst b = null;\nreturn b.x;", new FakeBridge);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->line)->toBe(3)
        ->and($result->error->column)->toBeGreaterThanOrEqual(1)
        ->and($result->error->message)->toStartWith('TypeError: ')
        ->and($result->error->message)->not->toContain('line');
})->with($variants);

// The interpreter, workerd and the Cloudflare harness give these texts (rule 3.7; rule 1.5 does
// not compare them). Before, the engine named the ) or } of its form 1 wrapper.
it('reports a source that ends too early as the end of the input, at the end of the source', function (string $variant, string $source, int $line, int $column) {
    $error = runner($variant)->run($source, new FakeBridge)->error;

    expect([$error?->type, $error?->message, $error?->line, $error?->column])->toBe([ErrorType::Syntax, 'SyntaxError: Unexpected end of input', $line, $column]);
})->with($variants)->with([
    'missing }' => ['if (true) { return 1;', 1, 22],
    'unclosed call' => ['return f(1', 1, 11],
    'unclosed array' => ['return [1, 2', 1, 13],
    'unfinished expression' => ['return 1 +', 1, 11],
    'missing } before a last-line comment' => ["if (x) {\n  return 1;\n// c", 3, 5],
    'unclosed form 2' => ['async () => { return 1;', 1, 24],
]);

it('reports a stray closing token where it is in the source', function (string $variant, string $source, string $token, int $line, int $column) {
    $error = runner($variant)->run($source, new FakeBridge)->error;

    expect([$error?->type, $error?->message, $error?->line, $error?->column])->toBe([ErrorType::Syntax, "SyntaxError: Unexpected token '{$token}'", $line, $column]);
})->with($variants)->with([
    'stray }' => ['return 1; }', '}', 1, 11],
    'stray } on its own line' => ["return 1;\n}\nfoo();", '}', 2, 1],
    'wrapper escape' => ['return 1; }) + (function(){', '}', 1, 11],
    'stray )' => ['return 1; )', ')', 1, 11],
    'stray ]' => ['return [1]]', ']', 1, 11],
    'missing ) in a call' => ['return (1;', ';', 1, 10],
]);

it('keeps its own text for an unterminated string, template, comment or regexp', function (string $variant, string $source) {
    // V8 names these (for example "Unterminated template literal"); they are not the end of the input.
    $error = runner($variant)->run($source, new FakeBridge)->error;

    expect($error?->type)->toBe(ErrorType::Syntax)
        ->and($error->message)->toStartWith('SyntaxError: ')
        ->and($error->message)->not->toBe('SyntaxError: Unexpected end of input');
})->with($variants)->with([
    'string' => ['return "abc'],
    'template' => ['return `abc'],
    'open substitution' => ['return `a${x'],
    'comment' => ['/* x'],
    'regexp' => ['return /ab'],
]);

it('gives the bridge text as the message of an uncaught tool error', function (string $variant) {
    $bridge = new FakeBridge(['fail' => fn () => throw new ToolCallFailed('No access.')]);
    $result = runner($variant)->run("const a = 1;\nawait tools.fail({});", $bridge);

    expect($result->error->type)->toBe(ErrorType::Tool)
        ->and($result->error->message)->toBe('No access.')
        ->and($result->toolCalls)->toBe(1);
})->with($variants);

it('uses the seed for Math.random and the clock for Date', function (string $variant) {
    $result = runner($variant)->run('return [Math.random(), Math.random(), Date.now(), new Date().toISOString()];', new FakeBridge, null, new RunInputs(1_765_400_000_000, 42));

    // xorshift32 (rule 9.2).
    $state = 42;
    $expected = [];
    for ($i = 0; $i < 2; $i++) {
        $state ^= ($state << 13) & 0xFFFFFFFF;
        $state ^= $state >> 17;
        $state ^= ($state << 5) & 0xFFFFFFFF;
        $state &= 0xFFFFFFFF;
        $expected[] = $state / 4294967296.0;
    }

    expect($result->value)->toBe([$expected[0], $expected[1], 1_765_400_000_000, '2025-12-10T20:53:20.000Z']);
})->with($variants);

it('moves large payloads both ways without a deadlock', function (string $variant) {
    $bridge = new FakeBridge(['blob' => fn (array $a) => ['data' => str_repeat('b', 2_000_000), 'echo' => strlen($a['data'])]]);
    $source = <<<'JS'
        for (let i = 0; i < 20; i++) console.log('l'.repeat(4000));
        const r = await tools.blob({ data: 'a'.repeat(1500000) });
        return [r.data.length, r.echo];
        JS;

    $result = runner($variant)->run($source, $bridge, new Limits(maxOutputBytes: 200_000));

    expect($result->ok)->toBeTrue()
        ->and($result->value)->toBe([2_000_000, 1_500_000])
        ->and($result->logs)->toHaveCount(20);
})->with($variants);

it('applies backpressure: results that the engine has not read stay under two lines', function (string $variant) {
    $bridge = new FakeBridge(['big' => fn (array $a) => str_repeat('y', 1_000_000)]);
    $source = 'const ps = []; for (let i = 0; i < 20; i++) ps.push(tools.big({})); const r = await Promise.all(ps); return r.length;';
    $peak = memory_get_peak_usage();
    $result = runner($variant)->run($source, $bridge, new Limits(maxMemoryBytes: 128 * 1024 * 1024));

    expect($result->ok)->toBeTrue()->and($result->json)->toBe('20')
        ->and(memory_get_peak_usage() - $peak)->toBeLessThan(16 * 1024 * 1024);
})->with($variants);

it('accepts form 2 with trailing semicolons and comments, and does not run form 1 twice', function (string $variant) {
    $bridge = new FakeBridge(['ping' => fn () => 'pong']);
    $runner = runner($variant);

    expect($runner->run("async () => 1;\n/* end */ // done", $bridge)->json)->toBe('1')
        ->and($runner->run("async () => 'http://x'; // c", $bridge)->json)->toBe('"http://x"')
        ->and($runner->run("async function main() { return await tools.ping({}); }\nreturn await main();", $bridge)->json)->toBe('"pong"')
        ->and(count($bridge->calls))->toBe(1);
})->with($variants);

/** Engines that are children of this PHP process and still run. */
function engineChildren(): array
{
    $found = [];
    // A process can end between glob() and the read: its /proc folder is
    // then gone. That is not a fault, so no warning may leave this loop.
    set_error_handler(static fn (): bool => true);
    try {
        foreach (glob('/proc/[0-9]*') ?: [] as $dir) {
            $stat = file_get_contents($dir.'/stat');
            if (is_string($stat) && str_contains($stat, '(codemode-engin') && (int) explode(' ', substr($stat, strrpos($stat, ')') + 2))[1] === getmypid()) {
                $found[] = (int) basename($dir);
            }
        }
    } finally {
        restore_error_handler();
    }

    return $found;
}

it('lets the InvalidArgumentException of a bridge value that is not JSON leave run() and stops the engine (F15, rule 5.3)', function (string $variant, mixed $value) {
    $bridge = new FakeBridge(['bad' => fn () => $value]);

    expect(fn () => runner($variant)->run('try { await tools.bad({}); } catch (e) { return "caught"; } return "sent";', $bridge))
        ->toThrow(InvalidArgumentException::class, 'The value is not JSON data (rule 5.3)')
        ->and(engineChildren())->toBe([]);
})->with($variants)->with([
    'INF' => [INF],
    'NAN in a list' => [[1, NAN]],
    'an object that is not stdClass' => [new ArrayObject([1])],
]);

it('carries a property name that starts with NUL both ways (F08)', function (string $variant) {
    $bridge = new FakeBridge(['echo' => fn (array $a) => $a]);
    $result = runner($variant)->run('const r = await tools.echo({ "\u0000a": 1, b: { "\u0000": [2] } }); return [r, Object.keys(r)];', $bridge);

    expect($result->error)->toBeNull()
        ->and($result->json)->toBe('[{"\u0000a":1,"b":{"\u0000":[2]}},["\u0000a","b"]]')
        ->and($bridge->calls[0]['arguments'])->toBe(["\0a" => 1, 'b' => ["\0" => [2]]]);
})->with($variants);

it('sends a result deeper than 500 levels as 501 levels, which ends the run with limit (rule 5.5)', function (string $variant) {
    $deep = 1;
    for ($i = 0; $i < 600; $i++) {
        $deep = [$deep];
    }
    $result = runner($variant)->run('await tools.deep({}); return 1;', new FakeBridge(['deep' => fn () => $deep]));

    expect($result->error?->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Depth limit exceeded: a value can nest at most 500 levels.');
})->with($variants);

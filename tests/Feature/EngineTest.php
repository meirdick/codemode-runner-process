<?php

declare(strict_types=1);

// The Rust engine itself: its sandbox, its limits, the profile it carries, and the parts of
// rules 13.7 and 13.9 that it claims exactly.

use CodeMode\ErrorType;
use CodeMode\Limits;
use CodeMode\Profile;
use CodeMode\RunInputs;
use CodeMode\Testing\FakeBridge;

$variants = ['glibc' => ['glibc'], 'musl' => ['musl']];

it('applies the seccomp filter inside the engine', function (string $variant) {
    $out = shell_exec(escapeshellarg(engineVariants()[$variant]).' --sandbox-selftest');

    expect($out)->toContain('layers: close-fds+rlimits+nodump+seccomp')
        ->toContain('open(/etc/passwd) = -1 Operation not permitted')
        ->toContain('socket(AF_INET) = -1 Operation not permitted')
        ->toContain('execve(/bin/sh) = -1 Operation not permitted')
        ->toContain('write(fd 3) = -1 Operation not permitted')
        // Signal 0 only checks the permission: the self-test sends no real signal.
        ->toContain('tgkill(parent, 0) = -1 Operation not permitted')
        ->toContain('tgkill(self, 0) = 0')
        ->toContain('allocate 32 MiB = ok');
})->with($variants);

it('carries the profile of the core package (no drift)', function () {
    $embedded = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/engine-rust/src/profile.json'), true);

    expect($embedded)->toBe(Profile::toArray());
});

it('gives the program no engine global, no file and no module', function (string $variant) {
    $source = <<<'JS'
        const names = ['print', 'std', 'os', 'scriptArgs', 'InternalError', 'bjson', 'performance', 'gc'];
        return [names.filter((n) => n in globalThis), typeof print];
        JS;
    $result = runner($variant)->run($source, new FakeBridge);

    expect($result->value)->toBe([['performance'], 'undefined']);

    // import() of any name ends the run with unsupported (rule 3.8); a catch does not help.
    $import = runner($variant)->run("try { await import('qjs:std'); return 'loaded'; } catch (e) { return 'caught'; }", new FakeBridge);
    expect($import->error?->type)->toBe(ErrorType::Unsupported);
})->with($variants);

it('enforces the memory limit with limit', function (string $variant) {
    $result = runner($variant)->run('const a = []; while (true) { a.push("x".repeat(10000) + a.length); }', new FakeBridge, new Limits(maxMemoryBytes: 32 * 1024 * 1024, timeoutMs: 5000));

    expect($result->ok)->toBeFalse()->and($result->error->type)->toBe(ErrorType::Limit);
})->with($variants);

it('ends uncaught infinite recursion with the engine limit text of rule 7.4', function (string $variant) {
    $result = runner($variant)->run('function f(n) { return f(n + 1) + 1; } return f(0);', new FakeBridge);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Engine limit exceeded: RangeError: Maximum call stack size exceeded');
})->with($variants);

it('supports 1000 nested plain calls and 500 nested async calls (rule 8.7)', function (string $variant) {
    $source = 'function f(n) { return n === 0 ? 0 : 1 + f(n - 1); } async function g(n) { return n === 0 ? 0 : 1 + await g(n - 1); } return [f(1000), await g(500)];';

    expect(runner($variant)->run($source, new FakeBridge)->json)->toBe('[1000,500]');
})->with($variants);

it('stops native code that ignores the interrupt with its own watchdog', function (string $variant) {
    $result = runner($variant)->run("return new Array(2 ** 32 - 1).join('').length;", new FakeBridge, new Limits(timeoutMs: 500));

    expect($result->error?->type)->toBe(ErrorType::Limit)
        ->and($result->stats['watchdog'] ?? null)->toBe(1)
        ->and($result->durationMs)->toBeLessThan(800.0);
})->with($variants);

it('formats the claimed time zones exactly as node does (intl-zones-exact)', function (string $variant) {
    // Every change of offset of the seven zones in the claimed years, the minutes around it, and
    // noon on the 1st of each month: node's texts, then the same instants in the engine.
    $cases = nodeScript('zone-sample.mjs');
    $source = <<<JS
        const cases = {$cases};
        const fields = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', weekday: 'short' };
        const formats = {};
        const wrong = [];
        for (const [zone, t, a, b] of cases) {
          formats[zone] ??= new Intl.DateTimeFormat('en-US', { ...fields, timeZone: zone });
          const x = formats[zone].format(t);
          const y = new Date(t).toLocaleString('en-US', { timeZone: zone });
          if (x !== a || y !== b) wrong.push([zone, t, x, a, y, b]);
        }
        return { count: cases.length, wrong: wrong.slice(0, 10) };
        JS;
    $result = runner($variant)->run($source, new FakeBridge, new Limits(timeoutMs: 60_000));

    expect($result->error)->toBeNull()
        ->and($result->value['count'])->toBeGreaterThan(15_000)
        ->and($result->value['wrong'])->toBe([]);
})->with($variants);

it('parses the accepted date texts as node does (rule 13.7)', function (string $variant) {
    // Texts that the harness parser takes, from engine-rust/tests/date-diff.mjs, with node's values.
    $sample = json_decode(nodeScript('date-diff.mjs', ['--sample=2000', (string) random_int(1, 1_000_000)]), true);
    $texts = json_encode(array_column($sample, 0));
    $result = runner($variant)->run("return {$texts}.map((t) => { const v = Date.parse(t); return Number.isNaN(v) ? 'NaN' : v; });", new FakeBridge, new Limits(maxOutputBytes: 1_000_000));

    expect($result->error)->toBeNull()->and($result->value)->toBe(array_column($sample, 1));
})->with($variants);

it('proves the date parser of the harness against node on 300000 random texts', function () {
    expect(nodeScript('date-diff.mjs', ['300000', (string) random_int(1, 1_000_000)]))->toMatch('/, 0 differ,/');
});

it('proves the Intl subset against node (quick mode of intl-diff)', function () {
    expect(nodeScript('intl-diff.mjs', ['--quick']))->toMatch('/ 0 differ/');
});

it('formats numbers, dates and ASCII text as node does', function (string $variant) {
    $source = <<<'JS'
        const d = new Date(Date.UTC(2024, 6, 1, 15, 4, 5));
        return [
          (1234567.891).toLocaleString(), (1234.5).toLocaleString('en-US', { style: 'currency', currency: 'USD' }),
          (0.256).toLocaleString('en-US', { style: 'percent' }), new Intl.NumberFormat('en-US', { maximumFractionDigits: 1 }).format(9.96),
          ['b', 'a', 'B', 'A', 'e', '_'].sort((x, y) => x.localeCompare(y)).join(' '),
          d.toLocaleDateString('en-US'), d.toLocaleString('en-GB'), d.toLocaleDateString('en-CA', { year: 'numeric', month: 'long', day: 'numeric' }),
          new Date(Date.UTC(2026, 0, 1)).toLocaleString('en-US', { timeZone: 'America/New_York' }),
        ];
        JS;
    $result = runner($variant)->run($source, new FakeBridge);

    expect($result->value)->toBe(['1,234,567.891', '$1,234.50', '26%', '10', '_ a A b B e', '7/1/2024', '01/07/2024, 15:04:05', 'July 1, 2024', '12/31/2025, 7:00:00 PM']);
})->with($variants);

it('ends the run with unsupported for a locale, a zone or a text outside the subset', function (string $variant, string $expression) {
    $result = runner($variant)->run("try { return {$expression}; } catch (e) { return 'caught ' + e.name; }", new FakeBridge, null, new RunInputs(0, 1));

    expect($result->error?->type)->toBe(ErrorType::Unsupported);
})->with($variants)->with([
    'locale' => "(1).toLocaleString('de-DE')",
    'zone' => "new Date(0).toLocaleString('en-US', { timeZone: 'Asia/Kolkata' })",
    'non-ASCII collation' => "'é'.localeCompare('e')",
    'collation option' => "'a10'.localeCompare('a2', undefined, { numeric: true })",
]);

it('gives the V8 double for each Math function, for ** and for toString(radix) (rule 13.11, F02)', function (string $variant) {
    // engine-rust/tests/math-sample.mjs: 300 random inputs for each function, with node's texts.
    // The reference is node on x86_64. node on another CPU can give other doubles (its V8 is built
    // with FMA contraction there), so on another CPU the texts come from tests/Fixtures/
    // math-sample-x86_64.json.gz, recorded with node 26.13 on x86_64. The source is the same on
    // each CPU: math-sample.mjs makes the inputs with integer operations only.
    $fixture = null;
    if (php_uname('m') !== 'x86_64') {
        $fixture = json_decode((string) gzdecode((string) file_get_contents(dirname(__DIR__).'/Fixtures/math-sample-x86_64.json.gz')), true);
    }
    $seed = $fixture['seed'] ?? random_int(1, 1_000_000);
    $sample = json_decode(nodeScript('math-sample.mjs', [(string) ($fixture['perFunction'] ?? 300), (string) $seed]), true);
    if ($fixture !== null) {
        expect(count($fixture['expected']))->toBe(count($sample['expected']));
        $sample['expected'] = $fixture['expected'];
    }
    $result = runner($variant)->run($sample['source'], new FakeBridge, new Limits(timeoutMs: 30_000, maxOutputBytes: 10_000_000, maxMemoryBytes: 512 * 1024 * 1024));

    expect($result->error)->toBeNull();
    $differ = array_values(array_filter(array_map(fn ($want, $got) => $want === $got ? null : "{$want} | engine {$got}", $sample['expected'], $result->value)));
    expect(count($sample['expected']))->toBeGreaterThan(7_000)
        ->and(array_slice($differ, 0, 10))->toBe([]);
})->with($variants);

it('sorts with the comparison calls of the V8 TimSort, also for an inconsistent comparator (rule 13.10, F01)', function (string $variant) {
    // engine-rust/tests/sort-sample.mjs: sort and toSorted on random arrays, with node's call counts and results.
    $sample = json_decode(nodeScript('sort-sample.mjs', ['120', (string) random_int(1, 1_000_000)]), true);
    $result = runner($variant)->run($sample['source'], new FakeBridge, new Limits(timeoutMs: 30_000, maxMemoryBytes: 256 * 1024 * 1024));

    expect($result->error)->toBeNull()->and($result->value)->toBe($sample['expected']);
})->with($variants);

it('gives the global object and the errors of a node 26 context (rule 13.4, F03)', function (string $variant) {
    $source = <<<'JS'
        const g = Object.getPrototypeOf(globalThis);
        return [
          String(globalThis), Object.getOwnPropertySymbols(globalThis).length, Object.getOwnPropertyNames(g), Object.getPrototypeOf(g) === Object.prototype,
          Object.getOwnPropertyNames(new Error('x', { cause: 1 })), 'stack' in Error.prototype, typeof new TypeError('t').stack,
          typeof Math.sumPrecise, typeof Error.prepareStackTrace, Object.getOwnPropertyNames(Function.prototype).includes('fileName'),
        ];
        JS;
    $result = runner($variant)->run($source, new FakeBridge);

    expect($result->value)->toBe(['[object Object]', 0, ['constructor'], true, ['stack', 'message', 'cause'], false, 'string', 'undefined', 'undefined', false]);
})->with($variants);

it('ends the run with unsupported at a built-in member that node has and QuickJS lacks (rule 13.4, F03)', function (string $variant) {
    $result = runner($variant)->run('try { RegExp.$1 } catch {} return 1;', new FakeBridge);

    expect($result->error?->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe(Profile::absentMessage('RegExp.$1'));
})->with($variants);

it('counts only the stack overflow of JSON.stringify as the depth limit, not a RangeError of toJSON (F04)', function (string $variant) {
    $own = runner($variant)->run('return { toJSON() { throw new RangeError("mine"); } };', new FakeBridge);
    $text = runner($variant)->run('return { toJSON() { throw new RangeError("Invalid string length"); } };', new FakeBridge);

    expect($own->error?->type)->toBe(ErrorType::Runtime)
        ->and($own->error->message)->toBe('The result is not JSON data. RangeError: mine')
        ->and($text->error?->type)->toBe(ErrorType::Limit)
        ->and($text->error->message)->toBe('Engine limit exceeded: RangeError: Invalid string length');
})->with($variants);

it('takes a spread of 200000 arguments, and gives a catchable stack overflow at 1000000 (F05)', function (string $variant) {
    $source = 'const a = new Array(200000).fill(1); let big; try { Math.max(...new Array(1000000).fill(1)); } catch (e) { big = [e.name, e.message]; } return [Math.max(...a), big];';

    expect(runner($variant)->run($source, new FakeBridge)->value)->toBe([1, ['RangeError', 'Maximum call stack size exceeded']]);
})->with($variants);

it('gives the V8 string length error as a catchable RangeError, uncaught as limit (F06)', function (string $variant) {
    $caught = runner($variant)->run('let s = "ab"; try { for (;;) s += s; } catch (e) { return [e.name, e.message, s.length]; }', new FakeBridge, new Limits(maxMemoryBytes: 1024 * 1024 * 1024));
    $uncaught = runner($variant)->run('let s = "ab"; for (;;) s += s;', new FakeBridge, new Limits(maxMemoryBytes: 1024 * 1024 * 1024));

    expect($caught->value)->toBe(['RangeError', 'Invalid string length', 268_435_456])
        ->and($uncaught->error?->type)->toBe(ErrorType::Limit)
        ->and($uncaught->error->message)->toBe('Engine limit exceeded: RangeError: Invalid string length');
})->with($variants);

it('reads an HTML comment as a comment before form 2 and at the start of a line (Annex B, F07)', function (string $variant) {
    $before = runner($variant)->run("<!-- note\nasync () => 14", new FakeBridge);
    $close = runner($variant)->run("const x = 1;\n--> note\nreturn x + 1;", new FakeBridge);

    expect($before->json)->toBe('14')->and($before->noValue)->toBeFalse()
        ->and($close->json)->toBe('2');
})->with($variants);

it('gives runtime for a RangeError that the program throws with the old QuickJS text (F10)', function (string $variant) {
    $result = runner($variant)->run('throw new RangeError("invalid array length");', new FakeBridge);

    expect($result->error?->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toBe('RangeError: invalid array length');
})->with($variants);

it('gives the memory limit for an ArrayBuffer above the memory of the run (F11)', function (string $variant) {
    $result = runner($variant)->run('const b = new ArrayBuffer(2 ** 31); return b.byteLength;', new FakeBridge);

    expect($result->error?->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Memory limit exceeded: a run can use at most 67108864 bytes.');
})->with($variants);

it('gives the memory limit, not a runner fault, for a source too large to prepare in the memory of the run', function (string $variant) {
    $result = runner($variant)->run(str_repeat("x = 1 + 2;\n", 300_000), new FakeBridge, new Limits(timeoutMs: 20_000));

    expect($result->error?->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Memory limit exceeded: a run can use at most 67108864 bytes.');
})->with($variants);

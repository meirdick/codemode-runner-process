<?php

// Timing of the process runner: a trivial run and a run with 10 tool calls.
//
//   php bench/timing.php [runs] [--v0=<engine of version 0>]
//
// "runner" rows go through ProcessRunner (spawn to RunResult). "raw" rows drive an engine with the
// same small loop for both versions (spawn, run message, answers, done), so that an engine of
// version 0 (protocol 1) and of version 1 (protocol 2) can be compared. Prints median and p95 in ms.

declare(strict_types=1);

use CodeMode\Process\ProcessRunner;
use CodeMode\Testing\FakeBridge;

require dirname(__DIR__).'/vendor/autoload.php';

$runs = 200;
$v0 = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--v0=')) {
        $v0 = substr($argument, 5);
    } elseif (ctype_digit($argument)) {
        $runs = (int) $argument;
    }
}

$programs = [
    'trivial' => 'return 1;',
    '10 calls' => 'let s = 0; for (let i = 0; i < 10; i++) s += (await tools.get_item({ id: i })).id; return s;',
];
$tool = fn (array $a): array => ['id' => $a['id'] ?? 0, 'name' => 'item'];

/** Milliseconds of one raw run: spawn to done. */
function raw(string $binary, int $protocol, string $source, Closure $tool): float
{
    $nonce = bin2hex(random_bytes(16));
    $limits = ['timeoutMs' => 10_000, 'maxToolCalls' => 50, 'maxOutputBytes' => 65_536, 'maxMemoryBytes' => 67_108_864, 'maxLineBytes' => 4_194_304];
    $message = $protocol === 2
        ? ['t' => 'run', 'v' => 2, 'nonce' => $nonce, 'source' => $source, 'tools' => ['get_item'], 'limits' => [...$limits, 'maxStackBytes' => 2_097_152], 'nowMs' => 1_796_083_200_000, 'seed' => 1]
        : ['t' => 'run', 'v' => 1, 'nonce' => $nonce, 'source' => $source, 'tools' => ['get_item'], 'limits' => [...$limits, 'maxSteps' => null], 'now' => 1_796_083_200_000, 'seed' => 1];
    $started = hrtime(true);
    $proc = proc_open([$binary], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
    fwrite($pipes[0], json_encode($message)."\n");
    while (($line = fgets($pipes[1])) !== false) {
        $msg = json_decode($line, true);
        if ($msg['t'] === 'call') {
            fwrite($pipes[0], json_encode(['t' => 'result', 'id' => $msg['id'], 'ok' => true, 'value' => $tool($msg['arguments'])])."\n");
        } elseif ($msg['t'] === 'done') {
            if ($msg['ok'] !== true) {
                throw new RuntimeException('run failed: '.$line);
            }
            break;
        }
    }
    $ms = (hrtime(true) - $started) / 1e6;
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return $ms;
}

/** @param  list<float>  $values */
function summary(array $values): string
{
    sort($values);
    $p = fn (float $q) => $values[min(count($values) - 1, (int) floor($q * count($values)))];

    return sprintf('median %6.2f ms   p95 %6.2f ms', $p(0.5), $p(0.95));
}

$rows = [];
foreach ($programs as $name => $source) {
    $runner = new ProcessRunner;
    $bridge = new FakeBridge(['get_item' => $tool]);
    $times = [];
    for ($i = 0; $i < $runs; $i++) {
        $t = hrtime(true);
        $result = $runner->run($source, $bridge);
        $times[] = (hrtime(true) - $t) / 1e6;
        if (! $result->ok) {
            throw new RuntimeException('run failed: '.$result->error?->message);
        }
    }
    $rows[] = sprintf('%-10s v1 runner %s', $name, summary($times));

    $engines = ['v1 raw   ' => [ProcessRunner::defaultBinary(), 2]];
    if ($v0 !== null) {
        $engines['v0 raw   '] = [$v0, 1];
    }
    foreach ($engines as $label => [$binary, $protocol]) {
        $times = [];
        for ($i = 0; $i < $runs; $i++) {
            $times[] = raw($binary, $protocol, $source, $tool);
        }
        $rows[] = sprintf('%-10s %s %s', $name, $label, summary($times));
    }
}
echo "runs: {$runs}\n".implode("\n", $rows)."\n";

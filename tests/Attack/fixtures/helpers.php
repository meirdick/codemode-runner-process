<?php

declare(strict_types=1);

use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Testing\FakeBridge;

/** Both engine builds, as a Pest dataset. */
function attackVariants(): array
{
    return ['glibc' => ['glibc'], 'musl' => ['musl']];
}

function attackBridge(): FakeBridge
{
    return new FakeBridge([
        'echo' => fn (array $a) => $a,
        'text' => fn (array $a) => $a['t'] ?? '',
        'big' => fn (array $a) => str_repeat('y', (int) ($a['n'] ?? 1000)),
        'fail' => fn (array $a) => throw new ToolCallFailed($a['m'] ?? 'failed'),
        'slow' => function (array $a) {
            usleep((int) ($a['ms'] ?? 100) * 1000);

            return 'slow';
        },
        // A deep host value: nested lists, keyed arrays, stdClass, or a chain of other objects,
        // optionally next to a value that is not JSON data (NAN or an object).
        'nested' => function (array $a) {
            $v = 1;
            for ($i = 0; $i < (int) ($a['depth'] ?? 10); $i++) {
                $v = match ($a['kind'] ?? 'list') {
                    'list' => [$v],
                    'assoc' => ['a' => $v],
                    'stdClass' => (object) ['a' => $v],
                    'objects' => new AttackLink($v),
                };
            }

            return match ($a['beside'] ?? null) {
                'NAN' => [$v, NAN],
                'object' => [$v, new DateTimeImmutable('@0')],
                default => $v,
            };
        },
    ]);
}

/** A host object that is not stdClass: a chain of them is a deep value that is not JSON data. */
final class AttackLink implements JsonSerializable
{
    public function __construct(private mixed $next) {}

    public function jsonSerialize(): mixed
    {
        return 'link';
    }
}

/**
 * Run one program in a child PHP with a memory_limit, so that a fatal error
 * of the host is a test result and does not end the test process.
 *
 * @return array{exit: int, signal: int|null, out: string}
 */
function runInChildPhp(string $variant, string $source, string $memoryLimit, array $limits = [], int $wallSeconds = 60, bool $ignoreArgs = false): array
{
    $cmd = [PHP_BINARY, '-d', "memory_limit={$memoryLimit}", '-d', 'zend.exception_ignore_args='.($ignoreArgs ? '1' : '0'), __DIR__.'/run-one.php', $variant, json_encode($limits)];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $source);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $until = time() + $wallSeconds;
    do {
        $out .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        usleep(10_000);
    } while ($status['running'] && time() < $until);
    if ($status['running']) {
        proc_terminate($proc, 9);
    }
    $out .= stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return ['exit' => $status['running'] ? -1 : $status['exitcode'], 'signal' => $status['signaled'] ? $status['termsig'] : null, 'out' => $out];
}

<?php

declare(strict_types=1);

// vendor/bin/codemode-engine-install (rule 15.5) and the checksum list in the package source.

use CodeMode\Process\EngineChecksums;
use CodeMode\Process\ProcessRunner;
use CodeMode\Testing\FakeBridge;

/** @return array{exit: int, out: string, err: string} */
function install(array $arguments): array
{
    $proc = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/bin/codemode-engine-install', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return ['exit' => proc_close($proc), 'out' => $out, 'err' => $err];
}

function scratchDir(): string
{
    $dir = sys_get_temp_dir().'/codemode-install-'.bin2hex(random_bytes(4));
    mkdir($dir, 0o700);

    return $dir;
}

it('lists the SHA-256 of both builds in bin/', function () {
    $cpu = CodeMode\Process\Platform::current()[1];

    expect(hash_file('sha256', engineVariants()['glibc']))->toBe(EngineChecksums::SHA256["codemode-engine-{$cpu}-linux-gnu"] ?? null)
        ->and(hash_file('sha256', engineVariants()['musl']))->toBe(EngineChecksums::SHA256["codemode-engine-{$cpu}-linux-musl"] ?? null);
});

it('installs a build from a local file, checks its protocol, and the runner uses it', function (string $variant) {
    $dir = scratchDir();
    try {
        $r = install(['--from='.engineVariants()[$variant], "--to={$dir}/codemode-engine"]);

        expect($r['exit'])->toBe(0)
            ->and($r['out'])->toContain('protocol '.EngineChecksums::PROTOCOL)
            ->and(is_executable("{$dir}/codemode-engine"))->toBeTrue()
            ->and((new ProcessRunner(binary: "{$dir}/codemode-engine"))->run('return 1 + 1;', new FakeBridge)->json)->toBe('2');
    } finally {
        @unlink("{$dir}/codemode-engine");
        rmdir($dir);
    }
})->with(['glibc' => ['glibc'], 'musl' => ['musl']]);

it('refuses a file whose SHA-256 is not in the list, and installs nothing', function () {
    $dir = scratchDir();
    try {
        file_put_contents("{$dir}/changed", file_get_contents(engineVariants()['musl'])."\0");
        $r = install(["--from={$dir}/changed", "--to={$dir}/codemode-engine"]);

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain('is not an engine build')
            ->and(file_exists("{$dir}/codemode-engine"))->toBeFalse()
            ->and(glob("{$dir}/.codemode-engine-*"))->toBe([]);
    } finally {
        @unlink("{$dir}/changed");
        rmdir($dir);
    }
});

it('names a bad argument and the usage', function () {
    $r = install(['--force']);

    expect($r['exit'])->toBe(1)->and($r['err'])->toContain('unknown argument --force. Usage: codemode-engine-install');
});

<?php

declare(strict_types=1);

// The release of the engine (DISTRIBUTION.md): one version in every place that states it, and the
// release URL of each asset.

use CodeMode\Process\EngineChecksums;

function releaseRoot(): string
{
    return dirname(__DIR__, 2);
}

/** The first output line of `<engine> --version`. */
function engineVersionLine(string $binary): string
{
    $proc = proc_open([$binary, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);

    return trim($out);
}

it('states one engine version in Cargo.toml, Cargo.lock, EngineChecksums and each build', function () {
    $cargo = (string) file_get_contents(releaseRoot().'/engine-rust/Cargo.toml');
    $lock = (string) file_get_contents(releaseRoot().'/engine-rust/Cargo.lock');
    preg_match('/^\[package\]\nname = "codemode-engine"\n(?:.*\n)*?version = "([^"]+)"/m', $cargo, $package);
    preg_match('/name = "codemode-engine"\nversion = "([^"]+)"/', $lock, $locked);

    expect($package[1] ?? null)->toBe(EngineChecksums::VERSION)
        ->and($locked[1] ?? null)->toBe(EngineChecksums::VERSION);
    foreach (engineVariants() as $binary) {
        expect(engineVersionLine($binary))->toBe('codemode-engine '.EngineChecksums::VERSION.' protocol '.EngineChecksums::PROTOCOL.' quickjs-ng 0.18.0');
    }
});

it('states the engine version in PROTOCOL.md and DISTRIBUTION.md', function () {
    expect((string) file_get_contents(releaseRoot().'/PROTOCOL.md'))->toContain('`codemode-engine '.EngineChecksums::VERSION.' protocol '.EngineChecksums::PROTOCOL.' quickjs-ng 0.18.0`')
        ->and((string) file_get_contents(releaseRoot().'/DISTRIBUTION.md'))->toContain('engine-v'.EngineChecksums::VERSION);
});

it('puts the release files into bin/ and runs the suite before the package tag (release order)', function () {
    // After the pin step, bin/ still holds the local build, whose hashes are not the pinned ones:
    // the suite fails until the release files are in bin/.
    $text = (string) file_get_contents(releaseRoot().'/DISTRIBUTION.md');
    preg_match('/^## Release order\n(.*?)^## /ms', $text, $section);
    preg_match_all('/^(\d+)\. (.*)$/m', $section[1] ?? '', $steps, PREG_SET_ORDER);
    $find = function (string $needle) use ($steps): ?int {
        foreach ($steps as $step) {
            if (str_contains($step[2], $needle)) {
                return (int) $step[1];
            }
        }

        return null;
    };

    $pin = $find('build.sh --pin');
    $fetch = $find('gh release download engine-v<version>');
    $intoBin = $find('codemode-engine-install --from=<folder>/codemode-engine-<cpu>-linux-musl --to=bin/codemode-engine-musl');
    $suite = $find('prlimit --core=1:1 vendor/bin/pest');
    $tag = $find('tag the package');

    expect([$pin, $fetch, $intoBin, $suite, $tag])->not->toContain(null)
        ->and($pin < $fetch && $fetch <= $intoBin && $intoBin <= $suite && $suite < $tag)->toBeTrue()
        ->and($section[1])->toContain('--from=<folder>/codemode-engine-<cpu>-linux-gnu --to=bin/codemode-engine`');
});

/** @return array{exit: int, out: string, err: string} */
function buildScript(array $arguments, array $env = []): array
{
    $proc = proc_open([releaseRoot().'/engine-rust/build.sh', ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH'), ...$env]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return ['exit' => proc_close($proc), 'out' => $out, 'err' => $err];
}

it('prints the EngineChecksums lines of built files (build.sh --checksums)', function () {
    $r = buildScript(['--checksums', engineVariants()['glibc'], engineVariants()['musl']]);
    $cpu = CodeMode\Process\Platform::current()[1];

    expect($r['exit'])->toBe(0)
        ->and($r['out'])->toBe(
            "        'codemode-engine-{$cpu}-linux-gnu' => '".hash_file('sha256', engineVariants()['glibc'])."',\n".
            "        'codemode-engine-{$cpu}-linux-musl' => '".hash_file('sha256', engineVariants()['musl'])."',\n"
        );
    expect(buildScript(['--checksums', releaseRoot().'/composer.json']))->exit->toBe(1)->err->toContain('is not an ELF file');
});

it('writes the hashes of built files into EngineChecksums (build.sh --pin)', function () {
    $cpu = CodeMode\Process\Platform::current()[1];
    $copy = sys_get_temp_dir().'/codemode-pin-'.bin2hex(random_bytes(4)).'.php';
    $source = (string) file_get_contents(releaseRoot().'/src/EngineChecksums.php');
    // One line with another hash, one line missing.
    $changed = preg_replace("/^        'codemode-engine-{$cpu}-linux-gnu' => '[0-9a-f]{64}',\n/m", '', $source);
    $changed = preg_replace("/('codemode-engine-{$cpu}-linux-musl' => ')[0-9a-f]{64}/", '${1}'.str_repeat('0', 64), (string) $changed);
    file_put_contents($copy, $changed);
    try {
        $r = buildScript(['--pin', engineVariants()['glibc'], engineVariants()['musl']], ['CODEMODE_CHECKSUMS_PHP' => $copy]);
        $pinned = (string) file_get_contents($copy);
    } finally {
        @unlink($copy);
    }

    expect($r['exit'])->toBe(0, $r['err'])
        ->and($pinned)->toContain("        'codemode-engine-{$cpu}-linux-gnu' => '".hash_file('sha256', engineVariants()['glibc'])."',\n")
        ->and($pinned)->toContain("        'codemode-engine-{$cpu}-linux-musl' => '".hash_file('sha256', engineVariants()['musl'])."',\n")
        ->and($pinned)->not->toContain(str_repeat('0', 64));
});

it('tries no blocked call in the sandbox self-test when the sandbox is not applied (qemu-user)', function () {
    // qemu-user has no seccomp (ENOSYS), so the aarch64 build there shows the path where the
    // sandbox fails. Only on a machine with qemu-aarch64-static and `build.sh --musl --arch=aarch64`.
    $engine = releaseRoot().'/bin/codemode-engine-aarch64-musl';
    if (! is_executable('/usr/bin/qemu-aarch64-static') || ! is_file($engine)) {
        $this->markTestSkipped('needs /usr/bin/qemu-aarch64-static and bin/codemode-engine-aarch64-musl');
    }
    $proc = proc_open(['/usr/bin/qemu-aarch64-static', $engine, '--sandbox-selftest'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    expect(proc_close($proc))->toBe(1)
        ->and($out.$err)->toContain('layers: NOT APPLIED: seccomp filter not applied')
        ->and($out.$err)->not->toContain('execve');
});

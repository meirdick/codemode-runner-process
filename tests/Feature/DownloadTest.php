<?php

declare(strict_types=1);

// The download of codemode-engine-install (DISTRIBUTION.md) against a local HTTP server, and the
// text for a platform with no engine build. The tests construct EngineInstaller with the base of
// the local server: only PHP code can do that, not an argument or an env variable of the script.

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Process\EngineChecksums;
use CodeMode\Process\EngineInstaller;
use CodeMode\Process\Platform;
use CodeMode\Process\ProcessRunnerFactory;
use CodeMode\RunnerFault;

/** The asset of this machine: the musl build of bin/ (on an ARM job its hash is pinned in the job). */
function downloadAsset(): string
{
    return EngineChecksums::defaultAsset() ?? 'codemode-engine-x86_64-linux-musl';
}

/** The local release server: python3 tests/fixtures/release-server.py, started once for this file. */
function releaseServer(): string
{
    static $server = null;
    if ($server === null) {
        $command = ['prlimit', '--core=1:1', 'python3', '-I', dirname(__DIR__).'/fixtures/release-server.py', engineVariants()['musl']];
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH')]);
        $port = (int) trim((string) fgets($pipes[1]));
        if ($port < 1024 || $port === 8787) {
            proc_terminate($proc);
            throw new RuntimeException('the release server did not start: '.stream_get_contents($pipes[2]));
        }
        $server = ['proc' => $proc, 'pipes' => $pipes, 'url' => "http://127.0.0.1:{$port}"];
        register_shutdown_function(static function () use ($proc): void {
            proc_terminate($proc);
            proc_close($proc);
        });
    }

    return $server['url'];
}

/** A port on 127.0.0.1 with no server. */
function closedPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr((string) strrchr((string) $name, ':'), 1);
}

function downloadDir(): string
{
    $dir = sys_get_temp_dir().'/codemode-download-'.bin2hex(random_bytes(4));
    mkdir($dir, 0o700);

    return $dir;
}

function removeDownloadDir(string $dir): void
{
    @chmod($dir, 0o700);
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            @unlink("{$dir}/{$name}");
        }
    }
    @rmdir($dir);
}

/**
 * Run the installer in this process.
 *
 * @param  list<string>  $arguments
 * @param  array<string, mixed>  $options  constructor arguments of EngineInstaller
 * @return array{exit: int, out: string, err: string}
 */
function download(array $arguments, array $options = [], ?string $envUrl = null): array
{
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');
    $installer = new EngineInstaller($out, $err, ...$options);
    $exit = $installer->main($arguments, $envUrl);
    rewind($out);
    rewind($err);

    return ['exit' => $exit, 'out' => (string) stream_get_contents($out), 'err' => (string) stream_get_contents($err)];
}

/** Installer options that point the default base at the local server, case $case. */
function localBase(string $case, array $more = []): array
{
    return ['releaseBase' => releaseServer().'/'.$case, 'loopbackHttp' => true, ...$more];
}

it('takes the release URL of this version from one https base', function () {
    expect(EngineChecksums::RELEASE_BASE)->toBe('https://github.com/meirdick/codemode/releases/download')
        ->and(EngineChecksums::releaseUrl('codemode-engine-x86_64-linux-musl'))->toBe('https://github.com/meirdick/codemode/releases/download/engine-v'.EngineChecksums::VERSION.'/codemode-engine-x86_64-linux-musl')
        ->and(EngineChecksums::assetFor('Linux', 'x86_64'))->toBe('codemode-engine-x86_64-linux-musl')
        ->and(EngineChecksums::assetFor('Linux', 'amd64'))->toBe('codemode-engine-x86_64-linux-musl');
});

it('installs to bin/codemode-engine of the package by default, where the runner looks', function () {
    expect(EngineInstaller::defaultTarget())->toBe(CodeMode\Process\ProcessRunner::defaultBinary());
});

it('reads CODEMODE_ENGINE_URL in the script', function () {
    $dir = downloadDir();
    try {
        $env = ['CODEMODE_ENGINE_URL' => releaseServer().'/good/engine-v'.EngineChecksums::VERSION];
        $proc = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/bin/codemode-engine-install', "--to={$dir}/codemode-engine"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        expect(proc_close($proc))->toBe(0, $err)
            ->and($out)->toContain('Installed '.downloadAsset())
            ->and(hash_file('sha256', "{$dir}/codemode-engine"))->toBe(EngineChecksums::SHA256[downloadAsset()]);
    } finally {
        removeDownloadDir($dir);
    }
});

it('refuses a release base that is not https, except loopback http for a test', function (string $base, bool $loopback) {
    expect(fn () => new EngineInstaller(STDOUT, STDERR, releaseBase: $base, loopbackHttp: $loopback))
        ->toThrow(InvalidArgumentException::class, 'https');
})->with([
    'http' => ['http://example.com/releases', false],
    'http with the test flag, not loopback' => ['http://example.com/releases', true],
    'loopback without the test flag' => ['http://127.0.0.1:9/releases', false],
    'file' => ['file:///tmp/releases', true],
]);

it('downloads the asset of this version from the default base, with no --from and no --url', function () {
    $dir = downloadDir();
    try {
        $r = download(["--to={$dir}/codemode-engine"], localBase('good'));

        expect($r['exit'])->toBe(0)
            ->and($r['out'])->toContain('Installed '.downloadAsset().' '.EngineChecksums::VERSION)
            ->and(hash_file('sha256', "{$dir}/codemode-engine"))->toBe(EngineChecksums::SHA256[downloadAsset()])
            ->and(is_executable("{$dir}/codemode-engine"))->toBeTrue()
            ->and(scandir($dir))->toBe(['.', '..', 'codemode-engine']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('refuses a redirect that is not https, also a relative one on the same server', function () {
    $dir = downloadDir();
    try {
        $r = download(["--to={$dir}/codemode-engine"], localBase('redirect-good'));

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain('which is not https')
            ->and(scandir($dir))->toBe(['.', '..']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('lets --url and CODEMODE_ENGINE_URL override the default base', function (string $how) {
    $dir = downloadDir();
    try {
        $url = releaseServer().'/good/engine-v'.EngineChecksums::VERSION;
        $r = $how === 'url'
            ? download(["--url={$url}", "--to={$dir}/codemode-engine"], localBase('missing'))
            : download(["--to={$dir}/codemode-engine"], localBase('missing'), envUrl: $url);

        expect($r['exit'])->toBe(0)
            ->and(hash_file('sha256', "{$dir}/codemode-engine"))->toBe(EngineChecksums::SHA256[downloadAsset()]);
    } finally {
        removeDownloadDir($dir);
    }
})->with(['url', 'env']);

it('fails with its own text and leaves no file', function (string $case, array $options, array $texts) {
    $dir = downloadDir();
    try {
        $r = download(["--to={$dir}/codemode-engine"], localBase($case, $options));

        expect($r['exit'])->toBe(1)
            ->and(scandir($dir))->toBe(['.', '..']);
        foreach ($texts as $text) {
            expect($r['err'])->toContain($text);
        }
    } finally {
        removeDownloadDir($dir);
    }
})->with([
    'a wrong hash' => ['wrong', [], [
        'expects '.EngineChecksums::SHA256[downloadAsset()],
        'is '.hash('sha256', (string) file_get_contents(dirname(__DIR__, 2).'/bin/codemode-engine-musl')."\0"),
        'Nothing was installed',
    ]],
    'no asset (404)' => ['missing', [], ['HTTP 404', 'has no release asset yet', 'build.sh --musl', '--from=', 'cargo', 'gcc', 'zig', 'rustup target add']],
    'a truncated body' => ['truncated', [], ['ended early']],
    'a declared size over the limit' => ['huge-declared', [], ['larger than 16777216 bytes']],
    'a body over the limit with no length' => ['huge-stream', ['maxBytes' => 4_194_304], ['larger than 4194304 bytes']],
    'a redirect to http' => ['redirect-http', [], ['redirected', 'which is not https']],
    'a slow server' => ['slow', ['totalTimeoutMs' => 1_000], ['took longer than 1 s']],
]);

it('names engine-rust/build.sh of this folder after a 404 when the source is there (a clone of the repository)', function () {
    $dir = downloadDir();
    try {
        $root = dirname(__DIR__, 2);
        $r = download(["--to={$dir}/codemode-engine"], localBase('missing'));

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain("Build the engine with {$root}/engine-rust/build.sh --musl")
            ->and($r['err'])->toContain("--from={$root}/bin/codemode-engine-musl")
            ->and($r['err'])->not->toContain('git clone')
            ->and(scandir($dir))->toBe(['.', '..']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('names the repository, the tag and the source folder after a 404 when the package has no engine-rust/ (a Composer install)', function () {
    $dir = downloadDir();
    $root = downloadDir();
    try {
        $r = download(["--to={$dir}/codemode-engine"], localBase('missing', ['packageRoot' => $root]));
        $tag = EngineChecksums::tag();

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain('has no release asset yet')
            ->and($r['err'])->toContain('no engine source')
            ->and($r['err'])->toContain("git clone --branch {$tag} https://github.com/meirdick/codemode")
            ->and($r['err'])->toContain('packages/runner-process/engine-rust/build.sh --musl')
            ->and($r['err'])->toContain('--from=<clone>/packages/runner-process/bin/codemode-engine-musl')
            ->and($r['err'])->toContain('cargo, gcc, zig')
            ->and($r['err'])->toContain('rustup target add')
            ->and($r['err'])->toContain('CODEMODE_PROCESS_BINARY')
            ->and($r['err'])->not->toContain("{$root}/engine-rust")
            ->and(scandir($dir))->toBe(['.', '..']);
    } finally {
        removeDownloadDir($dir);
        removeDownloadDir($root);
    }
});

it('says that there is no network when it cannot connect', function () {
    $dir = downloadDir();
    try {
        $r = download(["--to={$dir}/codemode-engine"], ['releaseBase' => 'http://127.0.0.1:'.closedPort().'/x', 'loopbackHttp' => true]);

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain('cannot connect to 127.0.0.1')
            ->and($r['err'])->toContain('--from=')
            ->and(scandir($dir))->toBe(['.', '..']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('fails clearly when the target folder is not writable', function () {
    $dir = downloadDir();
    chmod($dir, 0o500);
    try {
        $r = download(["--to={$dir}/codemode-engine"], localBase('good'));

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain("cannot write to {$dir}")
            ->and(scandir($dir))->toBe(['.', '..']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('downloads nothing when an engine of this version is in place', function () {
    $dir = downloadDir();
    try {
        copy(engineVariants()['musl'], "{$dir}/codemode-engine");
        chmod("{$dir}/codemode-engine", 0o755);
        // Nothing listens at this base: a download would fail.
        $r = download(["--to={$dir}/codemode-engine"], ['releaseBase' => 'http://127.0.0.1:'.closedPort().'/x', 'loopbackHttp' => true]);

        expect($r['exit'])->toBe(0)
            ->and($r['out'])->toContain('is already installed')
            ->and(scandir($dir))->toBe(['.', '..', 'codemode-engine']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('replaces an older engine', function () {
    $dir = downloadDir();
    try {
        file_put_contents("{$dir}/codemode-engine", "#!/bin/sh\necho codemode-engine 0.0.9 protocol 2\n");
        chmod("{$dir}/codemode-engine", 0o755);
        $r = download(["--to={$dir}/codemode-engine"], localBase('good'));

        expect($r['exit'])->toBe(0)
            ->and(hash_file('sha256', "{$dir}/codemode-engine"))->toBe(EngineChecksums::SHA256[downloadAsset()])
            ->and(scandir($dir))->toBe(['.', '..', 'codemode-engine']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('removes its temporary file when a signal stops the script', function (int $signal) {
    $dir = downloadDir();
    $env = ['CODEMODE_ENGINE_URL' => releaseServer().'/slow/engine-v'.EngineChecksums::VERSION, 'PATH' => (string) getenv('PATH')];
    $command = ['prlimit', '--core=1:1', PHP_BINARY, dirname(__DIR__, 2).'/bin/codemode-engine-install', "--to={$dir}/codemode-engine"];
    $proc = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    try {
        // Wait until the slow download has started and its temporary file is there.
        $until = microtime(true) + 10;
        while (glob("{$dir}/.codemode-engine-*.part") === [] && microtime(true) < $until) {
            usleep(20_000);
        }
        expect(glob("{$dir}/.codemode-engine-*.part"))->toHaveCount(1);
        usleep(300_000);
        posix_kill(proc_get_status($proc)['pid'], $signal);

        $until = microtime(true) + 5;
        while (($status = proc_get_status($proc))['running'] && microtime(true) < $until) {
            usleep(20_000);
        }
        if ($status['running']) {
            posix_kill($status['pid'], SIGKILL);
            $this->fail("the script did not stop on signal {$signal}");
        }

        expect(scandir($dir))->toBe(['.', '..'])
            ->and($status['signaled'] ? $status['termsig'] : $status['exitcode'])->toBe($status['signaled'] ? $signal : 128 + $signal);
    } finally {
        proc_close($proc);
        removeDownloadDir($dir);
    }
})->with(['SIGINT' => [SIGINT], 'SIGTERM' => [SIGTERM], 'SIGHUP' => [SIGHUP]]);

it('removes a stale temporary file of an earlier run, and keeps a new one', function () {
    $dir = downloadDir();
    try {
        // An old file of a script that SIGKILL stopped, and a new one that a running script may own.
        touch("{$dir}/.codemode-engine-0123456789ab.part", time() - 3600);
        touch("{$dir}/.codemode-engine-ba9876543210.part");
        touch("{$dir}/other.part", time() - 3600);
        $r = download(["--to={$dir}/codemode-engine"], localBase('good'));

        $names = scandir($dir, SCANDIR_SORT_NONE) ?: [];
        sort($names, SORT_STRING);

        expect($r['exit'])->toBe(0, $r['err'])
            ->and($names)->toBe(['.', '..', '.codemode-engine-ba9876543210.part', 'codemode-engine', 'other.part']);
    } finally {
        removeDownloadDir($dir);
    }
});

it('names the platform and what to use there when it has no build', function (string $os, string $cpu, array $texts) {
    if (EngineChecksums::assetFor($os, $cpu) !== null) {
        $this->markTestSkipped("this version has a build for {$os} {$cpu}");
    }
    $r = download(['--to=/nonexistent/codemode-engine'], ['os' => $os, 'cpu' => $cpu]);

    expect($r['exit'])->toBe(1);
    foreach ([...$texts, 'Builds: Linux x86_64', 'the interpreter runner', 'the Cloudflare runner'] as $text) {
        expect($r['err'])->toContain($text);
    }
})->with([
    'macOS' => ['Darwin', 'arm64', ['no build for macOS aarch64', 'needs Linux']],
    'Windows' => ['Windows', 'AMD64', ['no build for Windows x86_64', 'needs Linux']],
    'Linux aarch64' => ['Linux', 'aarch64', ['no build for Linux aarch64']],
    'Linux riscv64' => ['Linux', 'riscv64', ['no build for Linux riscv64']],
]);

it('gives the platform text as the fault of the factory', function (string $os, string $cpu, array $block, string $text) {
    if (EngineChecksums::assetFor($os, $cpu) !== null) {
        $this->markTestSkipped("this version has a build for {$os} {$cpu}");
    }
    try {
        (new ProcessRunnerFactory($os, $cpu))->make($block);
        $this->fail('no fault');
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->toBe(RunnerFault::Misconfigured)
            ->and($e->getMessage())->toContain($text)
            ->and($e->getMessage())->toContain('the interpreter runner');
    }
})->with([
    'macOS' => ['Darwin', 'arm64', ['driver' => 'process'], 'no build for macOS aarch64'],
    'macOS with a binary' => ['Darwin', 'x86_64', ['driver' => 'process', 'binary' => '/opt/engine'], 'no build for macOS x86_64'],
    'Windows' => ['Windows', 'AMD64', ['driver' => 'process'], 'no build for Windows x86_64'],
    'Linux aarch64' => ['Linux', 'aarch64', ['driver' => 'process'], 'set the key binary'],
]);

it('lets a Linux CPU with no build run an engine that the binary key names', function () {
    $runner = (new ProcessRunnerFactory('Linux', 'aarch64'))->make(['driver' => 'process', 'binary' => engineVariants()['musl']]);

    expect($runner->binary())->toBe(engineVariants()['musl']);
});

it('names the CPU in the same way for each spelling', function () {
    expect(Platform::cpu('AMD64'))->toBe('x86_64')
        ->and(Platform::cpu('amd64'))->toBe('x86_64')
        ->and(Platform::cpu('arm64'))->toBe('aarch64')
        ->and(Platform::noBuild('Linux', 'x86_64'))->toBeNull();
});

it('says that the --url base holds the asset file directly when the mirror has no file (HTTP 404)', function () {
    $dir = downloadDir();
    try {
        $r = download(['--url='.releaseServer().'/missing', "--to={$dir}/codemode-engine"]);

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain('HTTP 404')
            ->and($r['err'])->toContain('holds the asset file directly')
            ->and($r['err'])->toContain('CODEMODE_ENGINE_URL');
    } finally {
        removeDownloadDir($dir);
    }
});

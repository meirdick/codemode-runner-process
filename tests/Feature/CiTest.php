<?php

declare(strict_types=1);

// The scripts that .github/workflows/engine.yml runs (DISTRIBUTION.md, "Release order"). The
// workflow itself cannot run here; these scripts can. gh is a fake that keeps the files of the
// release in a folder.

/** @return array{exit: int, out: string, err: string} */
function ciRun(array $command, array $env = []): array
{
    $proc = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH'), ...$env]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return ['exit' => proc_close($proc), 'out' => $out, 'err' => $err];
}

/** A folder with a fake gh on PATH, the files of the release (release/) and local files (dist/). */
function fakeRelease(): string
{
    $dir = sys_get_temp_dir().'/codemode-ci-'.bin2hex(random_bytes(4));
    mkdir("{$dir}/bin", 0o700, true);
    mkdir("{$dir}/release");
    mkdir("{$dir}/dist");
    file_put_contents("{$dir}/bin/gh", <<<'SH'
        #!/usr/bin/env bash
        # A fake gh: the assets of the release are the files in $FAKE_RELEASE.
        set -euo pipefail
        echo "gh $*" >>"$FAKE_RELEASE.log"
        [[ "$1" == release ]] || exit 2
        case "$2" in
          view) ls -1 "$FAKE_RELEASE" ;;
          download)
            [[ "$4" == --pattern && "$6" == --dir ]] || exit 2
            cp "$FAKE_RELEASE/$5" "$7/" ;;
          upload)
            shift 3
            for f in "$@"; do
              n="$(basename "$f")"
              [[ ! -e "$FAKE_RELEASE/$n" ]] || { echo "asset under the same name already exists: [$n]" >&2; exit 1; }
            done
            cp "$@" "$FAKE_RELEASE/" ;;
          *) exit 2 ;;
        esac
        SH);
    chmod("{$dir}/bin/gh", 0o755);

    return $dir;
}

function removeFakeRelease(string $dir): void
{
    foreach (['release', 'dist', 'bin'] as $sub) {
        foreach (array_diff(scandir("{$dir}/{$sub}") ?: [], ['.', '..']) as $name) {
            unlink("{$dir}/{$sub}/{$name}");
        }
        rmdir("{$dir}/{$sub}");
    }
    if (is_file("{$dir}/release.log")) {
        unlink("{$dir}/release.log");
    }
    rmdir($dir);
}

/** @return array{exit: int, out: string, err: string} */
function releaseUpload(string $dir, array $names): array
{
    $files = array_map(fn (string $n) => "{$dir}/dist/{$n}", $names);

    return ciRun([dirname(__DIR__, 2).'/ci/release-upload.sh', 'engine-v0.1.0', ...$files], ['PATH' => "{$dir}/bin:".getenv('PATH'), 'FAKE_RELEASE' => "{$dir}/release"]);
}

it('uploads every file to a release with no files', function () {
    $dir = fakeRelease();
    try {
        file_put_contents("{$dir}/dist/codemode-engine-x86_64-linux-gnu", 'gnu');
        file_put_contents("{$dir}/dist/codemode-engine-x86_64-linux-musl", 'musl');
        $r = releaseUpload($dir, ['codemode-engine-x86_64-linux-gnu', 'codemode-engine-x86_64-linux-musl']);

        expect($r['exit'])->toBe(0, $r['err'])
            ->and(scandir("{$dir}/release"))->toBe(['.', '..', 'codemode-engine-x86_64-linux-gnu', 'codemode-engine-x86_64-linux-musl']);
    } finally {
        removeFakeRelease($dir);
    }
});

it('uploads only the missing files when a re-run finds some files on the release', function () {
    $dir = fakeRelease();
    try {
        // The first run: the aarch64 leg failed, so only the x86_64 files went up.
        file_put_contents("{$dir}/release/codemode-engine-x86_64-linux-musl", 'musl');
        file_put_contents("{$dir}/dist/codemode-engine-x86_64-linux-musl", 'musl');
        file_put_contents("{$dir}/dist/codemode-engine-aarch64-linux-musl", 'arm');
        $r = releaseUpload($dir, ['codemode-engine-x86_64-linux-musl', 'codemode-engine-aarch64-linux-musl']);

        expect($r['exit'])->toBe(0, $r['err'])
            ->and($r['out'])->toContain('codemode-engine-x86_64-linux-musl is on the release already, with the same SHA-256')
            ->and(file_get_contents("{$dir}/release/codemode-engine-aarch64-linux-musl"))->toBe('arm')
            ->and((string) file_get_contents("{$dir}/release.log"))->not->toContain('--clobber');
    } finally {
        removeFakeRelease($dir);
    }
});

it('changes no file of the release, and uploads nothing, when a file on it has another SHA-256', function () {
    $dir = fakeRelease();
    try {
        file_put_contents("{$dir}/release/codemode-engine-x86_64-linux-musl", 'released');
        file_put_contents("{$dir}/dist/codemode-engine-x86_64-linux-musl", 'rebuilt');
        file_put_contents("{$dir}/dist/codemode-engine-aarch64-linux-musl", 'arm');
        $r = releaseUpload($dir, ['codemode-engine-aarch64-linux-musl', 'codemode-engine-x86_64-linux-musl']);

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain(hash('sha256', 'released'))
            ->and($r['err'])->toContain(hash('sha256', 'rebuilt'))
            ->and(file_get_contents("{$dir}/release/codemode-engine-x86_64-linux-musl"))->toBe('released')
            ->and(file_exists("{$dir}/release/codemode-engine-aarch64-linux-musl"))->toBeFalse();
    } finally {
        removeFakeRelease($dir);
    }
});

it('refuses a file name that is not an engine asset name', function () {
    $dir = fakeRelease();
    try {
        file_put_contents("{$dir}/dist/codemode-engine-*", 'x');
        $r = releaseUpload($dir, ['codemode-engine-*']);

        expect($r['exit'])->toBe(1)
            ->and($r['err'])->toContain('is not an engine asset name')
            ->and(scandir("{$dir}/release"))->toBe(['.', '..']);
    } finally {
        removeFakeRelease($dir);
    }
});

/** @return array{exit: int, out: string, err: string} */
function requireRun(string $junit, array $patterns): array
{
    $file = sys_get_temp_dir().'/codemode-junit-'.bin2hex(random_bytes(4)).'.xml';
    file_put_contents($file, $junit);
    try {
        return ciRun([PHP_BINARY, dirname(__DIR__, 2).'/ci/require-run.php', $file, ...$patterns]);
    } finally {
        @unlink($file);
    }
}

function junit(string $cases): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites><testsuite name="all" tests="3">{$cases}</testsuite></testsuites>
        XML;
}

it('passes when every test that a pattern names ran and passed', function () {
    $r = requireRun(junit(
        '<testcase name="it applies the seccomp filter" file="/p/tests/Feature/EngineTest.php::it applies the seccomp filter"/>'.
        '<testcase name="[medium] refuses to run when the seccomp filter cannot be applied" file="/p/tests/Attack/RustEngineTest.php::x"/>'.
        '<testcase name="it skips on qemu" file="/p/tests/Feature/ReleaseTest.php::it skips on qemu"><skipped/></testcase>'
    ), ['seccomp', 'tests/Attack/']);

    expect($r['exit'])->toBe(0, $r['err'])->and($r['out'])->toContain('2 required tests ran');
});

it('fails when a test that a pattern names was skipped, failed or is not there', function (string $cases, array $patterns, string $text) {
    $r = requireRun(junit($cases), $patterns);

    expect($r['exit'])->toBe(1)->and($r['err'])->toContain($text);
})->with([
    'skipped' => [
        '<testcase name="[medium] refuses to run when the seccomp filter cannot be applied" file="/p/tests/Attack/RustEngineTest.php::x"><skipped/></testcase>',
        ['seccomp'], 'skipped: [medium] refuses to run when the seccomp filter cannot be applied',
    ],
    'failed' => [
        '<testcase name="it applies the seccomp filter" file="/p/tests/Feature/EngineTest.php::x"><failure>no</failure></testcase>',
        ['seccomp'], 'failed: it applies the seccomp filter',
    ],
    'no test' => [
        '<testcase name="it adds" file="/p/tests/Feature/MathTest.php::x"/>',
        ['seccomp'], 'no test matches seccomp',
    ],
]);

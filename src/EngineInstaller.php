<?php

declare(strict_types=1);

namespace CodeMode\Process;

use InvalidArgumentException;
use RuntimeException;

/**
 * The work of vendor/bin/codemode-engine-install (rule 15.5, DISTRIBUTION.md).
 *
 * The engine comes from a local file (--from), from <base>/<asset> (--url or the env
 * CODEMODE_ENGINE_URL), or by default from the release of this version:
 * EngineChecksums::releaseUrl(<asset>). The installer:
 *
 * - refuses a platform with no build, and names the runners that work there (Platform);
 * - downloads nothing when the target holds a build of this version already;
 * - writes to a new file in the target folder (mode 600), never to the target itself;
 * - downloads with curl, with a connect timeout, a total timeout and a size limit, follows at
 *   most 5 redirects and only to https, and needs https for the default URL;
 * - checks the SHA-256 against EngineChecksums before the file gets an execute bit or its name;
 * - runs `--version` and checks the version and the protocol;
 * - then renames the file to the target. After a failure no file of the installer stays.
 *
 * It starts no shell: the only child is the engine, with an argv array.
 * bin/codemode-engine-install loads this file without Composer, with EngineChecksums.php and
 * Platform.php.
 */
final class EngineInstaller
{
    public const CONNECT_TIMEOUT_MS = 10_000;

    public const TOTAL_TIMEOUT_MS = 120_000;

    /** About 9 times the size of the musl build of 0.1.0. */
    public const MAX_BYTES = 16_777_216;

    public const MAX_REDIRECTS = 5;

    /** A temporary file of this script that has not changed for this time is left from a stopped run. */
    public const STALE_SECONDS = 600;

    /** The repository with the engine source (packages/runner-process/engine-rust). */
    public const SOURCE_REPOSITORY = 'https://github.com/meirdick/codemode';

    public const USAGE ='Usage: codemode-engine-install [--from=<path>] [--url=<base url>] [--to=<path>]';

    private readonly string $os;

    private readonly string $cpu;

    /** The folder of this package: the text for a local build looks for engine-rust/ in it. */
    private readonly string $packageRoot;

    /** The reason of the last warning of quiet(), or ''. */
    private string $lastError = '';

    /**
     * @param  resource  $out
     * @param  resource  $err
     * @param  string  $releaseBase  the base of the default download. It must be https.
     * @param  bool  $loopbackHttp  for tests only: an http base on 127.0.0.1, ::1 or localhost is
     *                              allowed. Redirects stay https only. The script never sets it.
     * @param  string|null  $os  the OS family; null for this process (tests give another)
     * @param  string|null  $cpu  the CPU; null for this process (tests give another)
     * @param  string|null  $packageRoot  the folder of this package; null for the real one (tests
     *                                    give a folder with no engine-rust/, as in a Composer install)
     */
    public function __construct(
        private $out,
        private $err,
        private readonly string $releaseBase = EngineChecksums::RELEASE_BASE,
        private readonly bool $loopbackHttp = false,
        private readonly int $connectTimeoutMs = self::CONNECT_TIMEOUT_MS,
        private readonly int $totalTimeoutMs = self::TOTAL_TIMEOUT_MS,
        private readonly int $maxBytes = self::MAX_BYTES,
        ?string $os = null,
        ?string $cpu = null,
        ?string $packageRoot = null,
    ) {
        $this->packageRoot = $packageRoot ?? dirname(__DIR__);
        if (self::scheme($releaseBase) !== 'https' && ! ($loopbackHttp && self::isLoopbackHttp($releaseBase))) {
            throw new InvalidArgumentException("The release base must be an https URL, got {$releaseBase}.");
        }
        [$currentOs, $currentCpu] = Platform::current();
        $this->os = $os ?? $currentOs;
        $this->cpu = Platform::cpu($cpu ?? $currentCpu);
    }

    /** bin/codemode-engine of this package: where ProcessRunner looks by default. */
    public static function defaultTarget(): string
    {
        return dirname(__DIR__).'/bin/codemode-engine';
    }

    /**
     * @param  list<string>  $arguments  the arguments of the script, without its name
     * @param  string|null  $envUrl  the value of CODEMODE_ENGINE_URL, or null
     * @return int the exit code: 0 on success, 1 on any failure
     */
    public function main(array $arguments, ?string $envUrl = null): int
    {
        try {
            $this->install($arguments, $envUrl === '' ? null : $envUrl);

            return 0;
        } catch (RuntimeException $e) {
            fwrite($this->err, 'codemode-engine-install: '.$e->getMessage()."\n");

            return 1;
        }
    }

    /** @param  list<string>  $arguments */
    private function install(array $arguments, ?string $envUrl): void
    {
        $options = ['from' => null, 'url' => null, 'to' => null];
        foreach ($arguments as $argument) {
            if (preg_match('/^--(from|url|to)=(.+)$/s', $argument, $m) !== 1) {
                self::fail("unknown argument {$argument}. ".self::USAGE);
            }
            $options[$m[1]] = $m[2];
        }

        $noBuild = Platform::noBuild($this->os, $this->cpu);
        if ($noBuild !== null) {
            self::fail($noBuild);
        }
        $asset = (string) EngineChecksums::assetFor($this->os, $this->cpu);
        $to = $options['to'] ?? self::defaultTarget();

        $url = null;
        if ($options['from'] === null) {
            $base = $options['url'] ?? $envUrl;
            if ($base !== null && ! in_array(self::scheme($base), ['http', 'https'], true)) {
                self::fail("the base URL {$base} must be an http or https URL.");
            }
            $url = $base === null ? EngineChecksums::releaseUrl($asset, $this->releaseBase) : rtrim($base, '/').'/'.$asset;
            $installed = $this->installedBuild($to);
            if ($installed !== null) {
                fwrite($this->out, 'codemode-engine '.EngineChecksums::VERSION." is already installed at {$to} ({$installed}). Nothing to download.\n");

                return;
            }
        }

        $dir = dirname($to);
        if (! is_dir($dir) && ! $this->quiet(fn () => mkdir($dir, 0o755, true))) {
            self::fail("cannot create the folder {$dir}{$this->lastError}. Pass --to=<path> for another place.");
        }
        $this->removeStale($dir);
        $temporary = $dir.'/.codemode-engine-'.bin2hex(random_bytes(6)).'.part';
        // A signal (Ctrl-C, the SIGTERM of a supervisor) runs no finally block: the handlers
        // remove the temporary file first.
        $restoreSignals = $this->removeOnSignal($temporary);
        $umask = umask(0o077);
        $handle = $this->quiet(fn () => fopen($temporary, 'xb'));
        umask($umask);
        if (! is_resource($handle)) {
            $restoreSignals();
            self::fail("cannot write to {$dir}{$this->lastError}. Make the folder writable for this user, or pass --to=<path> for another place.");
        }

        try {
            $this->quiet(fn () => chmod($temporary, 0o600));
            if ($url === null) {
                $source = (string) $options['from'];
                $sha256 = $this->copyFrom($source, $handle);
            } else {
                $source = $url;
                $sha256 = $this->download($url, $options['url'] === null && $envUrl === null, $handle);
            }
            if (! fclose($handle)) {
                self::fail("cannot write to {$dir}. Nothing was installed.");
            }

            // The hash first: the file gets no execute bit and no final name before it matches.
            if ($url === null) {
                $asset = EngineChecksums::assetOf($sha256)
                    ?? self::fail("the SHA-256 of {$source} ({$sha256}) is not an engine build of version ".EngineChecksums::VERSION.'. Nothing was installed.');
            } elseif ($sha256 !== EngineChecksums::SHA256[$asset]) {
                self::fail("the SHA-256 of {$url} is {$sha256}, but version ".EngineChecksums::VERSION.' expects '.EngineChecksums::SHA256[$asset]." for {$asset}. Nothing was installed. The server gave another file than the release asset.");
            }

            if (! $this->quiet(fn () => chmod($temporary, 0o755))) {
                self::fail("cannot make {$temporary} executable. Nothing was installed.");
            }
            $version = $this->engineVersion($temporary);
            if ($version === null || $version[1] !== EngineChecksums::VERSION || (int) $version[2] !== EngineChecksums::PROTOCOL) {
                self::fail('the engine does not report version '.EngineChecksums::VERSION.' and protocol '.EngineChecksums::PROTOCOL.' (it printed '.json_encode($version[0] ?? '')."). Can files in {$dir} run? Nothing was installed.");
            }
            if (! $this->quiet(fn () => rename($temporary, $to))) {
                self::fail("cannot move the engine to {$to}{$this->lastError}. Nothing was installed.");
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (file_exists($temporary)) {
                $this->quiet(fn () => unlink($temporary));
            }
            $restoreSignals();
        }

        fwrite($this->out, "Installed {$asset} {$version[1]} (protocol {$version[2]}, sha256 {$sha256}) at {$to}.\n");
    }

    /**
     * Remove the temporary files of earlier runs that SIGKILL or a crash stopped: files in $dir
     * with the name of a temporary file of this script, owned by this user, and not changed for
     * STALE_SECONDS. A newer file can belong to a script that still runs, so it stays.
     */
    private function removeStale(string $dir): void
    {
        $before = time() - max(self::STALE_SECONDS, intdiv($this->totalTimeoutMs, 1000) * 2);
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        foreach ($this->quiet(fn () => scandir($dir)) ?: [] as $name) {
            if (preg_match('/^\.codemode-engine-[0-9a-f]{12}\.part$/', $name) !== 1) {
                continue;
            }
            $stat = $this->quiet(fn () => lstat("{$dir}/{$name}"));
            if (is_array($stat) && ($stat['mode'] & 0o170000) === 0o100000 && ($uid === null || $stat['uid'] === $uid) && $stat['mtime'] < $before) {
                $this->quiet(fn () => unlink("{$dir}/{$name}"));
            }
        }
    }

    /**
     * When pcntl is loaded: on SIGINT, SIGTERM or SIGHUP, remove $temporary and stop with that
     * signal (or exit 128 + the signal number). Returns the function that puts the earlier
     * handlers back.
     *
     * @return callable(): void
     */
    private function removeOnSignal(string $temporary): callable
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal') || ! function_exists('pcntl_signal_get_handler')) {
            return static function (): void {};
        }
        $signals = [SIGINT, SIGTERM, SIGHUP];
        $async = pcntl_async_signals(true);
        $earlier = [];
        foreach ($signals as $signal) {
            $earlier[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signal) use ($temporary): void {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
                // Stop with the signal itself, so that the parent sees it. pcntl blocks signals
                // while a handler runs, so unblock it after the kill.
                pcntl_signal($signal, SIG_DFL);
                if (function_exists('posix_kill') && function_exists('pcntl_sigprocmask')) {
                    posix_kill(getmypid(), $signal);
                    pcntl_sigprocmask(SIG_UNBLOCK, [$signal]);
                }
                exit(128 + $signal);
            });
        }

        return static function () use ($signals, $earlier, $async): void {
            foreach ($signals as $signal) {
                pcntl_signal($signal, $earlier[$signal] ?? SIG_DFL);
            }
            pcntl_async_signals($async);
        };
    }

    /** The asset name of the build at $to when it is a build of this version and can run, else null. */
    private function installedBuild(string $to): ?string
    {
        clearstatcache(true, $to);
        if (! is_file($to) || ! is_executable($to)) {
            return null;
        }
        $sha256 = $this->quiet(fn () => hash_file('sha256', $to));

        return is_string($sha256) ? EngineChecksums::assetOf($sha256) : null;
    }

    /**
     * Copy a local file into the temporary file. Returns its SHA-256.
     *
     * @param  resource  $handle
     */
    private function copyFrom(string $source, $handle): string
    {
        $in = is_file($source) ? $this->quiet(fn () => fopen($source, 'rb')) : false;
        if (! is_resource($in)) {
            self::fail("cannot read {$source}{$this->lastError}.");
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (! feof($in)) {
                $data = fread($in, 65536);
                if ($data === false) {
                    self::fail("cannot read {$source}.");
                }
                $bytes += strlen($data);
                if ($bytes > $this->maxBytes) {
                    self::fail("{$source} is larger than {$this->maxBytes} bytes, so it is not an engine build. Nothing was installed.");
                }
                if (fwrite($handle, $data) !== strlen($data)) {
                    self::fail('cannot write the engine to the folder of the target. Nothing was installed.');
                }
                hash_update($hash, $data);
            }
        } finally {
            fclose($in);
        }

        return hash_final($hash);
    }

    /**
     * Download $url into the temporary file. Returns its SHA-256.
     *
     * @param  bool  $isDefault  the URL is the release URL of this version
     * @param  resource  $handle
     */
    private function download(string $url, bool $isDefault, $handle): string
    {
        if (! extension_loaded('curl')) {
            self::fail("the download needs the PHP extension curl. Install it, or download {$url} and run codemode-engine-install --from=<file>.");
        }
        $deadline = hrtime(true) + $this->totalTimeoutMs * 1_000_000;
        $first = $url;
        for ($hop = 0; ; $hop++) {
            $answer = $this->fetch($url, $hop === 0 ? ($isDefault && ! $this->loopbackHttp ? 'https' : 'http,https') : 'https', $deadline, $handle);
            if ($answer['status'] >= 300 && $answer['status'] < 400) {
                $location = $answer['location'];
                if ($location === null) {
                    self::fail("the server answered HTTP {$answer['status']} for {$url} with no Location. Nothing was installed.");
                }
                if (self::scheme($location) !== 'https') {
                    self::fail("the server redirected {$url} to {$location}, which is not https. The script follows only https redirects. Nothing was installed.");
                }
                if ($hop >= self::MAX_REDIRECTS) {
                    self::fail("more than ".self::MAX_REDIRECTS." redirects from {$first}. Nothing was installed.");
                }
                $url = $location;

                continue;
            }
            if ($answer['status'] === 404) {
                self::fail($isDefault
                    ? "no release asset at {$url} (HTTP 404): engine version ".EngineChecksums::VERSION.' has no release asset yet. '.$this->localBuildText()
                    : "no file at {$url} (HTTP 404). The script downloads <base url>/<asset name>, so the base of --url or CODEMODE_ENGINE_URL holds the asset file directly (for example https://mirror.example/engine-v".EngineChecksums::VERSION."), not the root of the releases. Nothing was installed.");
            }
            if ($answer['status'] !== 200) {
                self::fail("the server answered HTTP {$answer['status']} for {$url}. Nothing was installed.");
            }

            return $answer['sha256'];
        }
    }

    /**
     * How to build the engine on this machine. A clone of the repository has engine-rust/ in the
     * package. The Composer package has no engine-rust/ (.gitattributes, export-ignore): then the
     * text names the repository, the tag of this engine version and the folder of the source.
     */
    private function localBuildText(): string
    {
        $root = $this->packageRoot;
        $needs = "The build needs cargo, gcc, zig (the C compiler of the static build) and the Rust target of this CPU: rustup target add {$this->cpu}-unknown-linux-musl.";
        if (is_file("{$root}/engine-rust/build.sh")) {
            return "Build the engine with {$root}/engine-rust/build.sh --musl and run codemode-engine-install --from={$root}/bin/codemode-engine-musl. {$needs}";
        }
        $tag = EngineChecksums::tag();

        return "This copy of the package has no engine source. The source is in the folder packages/runner-process/engine-rust of ".self::SOURCE_REPOSITORY.", tag {$tag}: git clone --branch {$tag} ".self::SOURCE_REPOSITORY.'.'
            ." In the clone, run packages/runner-process/engine-rust/build.sh --musl, then codemode-engine-install --from=<clone>/packages/runner-process/bin/codemode-engine-musl. {$needs}"
            ." --from takes only a file with a SHA-256 in {$root}/src/EngineChecksums.php, and another toolchain can give other bytes. For such a build, set the key binary of the process runner (CODEMODE_PROCESS_BINARY in Laravel) to its absolute path.";
    }

    /**
     * One request with no redirect. The body of a 200 answer goes into the file.
     *
     * @param  string  $protocols  the schemes that curl may use for this request
     * @param  resource  $handle
     * @return array{status: int, location: ?string, sha256: string}
     */
    private function fetch(string $url, string $protocols, int $deadline, $handle): array
    {
        $remainingMs = intdiv($deadline - hrtime(true), 1_000_000);
        if ($remainingMs < 1) {
            self::fail("the download of {$url} took longer than ".self::seconds($this->totalTimeoutMs).' s. Nothing was installed.');
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $hash = hash_init('sha256');
        $bytes = 0;
        $other = 0;
        $abort = null;
        $ch = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min($this->connectTimeoutMs, $remainingMs),
            CURLOPT_TIMEOUT_MS => $remainingMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => $this->maxBytes,
            CURLOPT_USERAGENT => 'codemode-engine-install/'.EngineChecksums::VERSION,
            CURLOPT_HTTPHEADER => ['Accept: application/octet-stream'],
            // curl calls this about once a second, also when no data comes. It is PHP code, so a
            // signal handler of removeOnSignal() runs then and not only after curl_exec().
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn (): int => 0,
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$bytes, &$other, &$abort, $hash, $handle): int {
                $length = strlen($data);
                if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
                    // The body of a redirect or an error: not the asset. Read at most 64 KiB of it.
                    $other += $length;

                    return $other > 65_536 ? 0 : $length;
                }
                if ($bytes + $length > $this->maxBytes) {
                    $abort = 'size';

                    return 0;
                }
                if (fwrite($handle, $data) !== $length) {
                    $abort = 'write';

                    return 0;
                }
                hash_update($hash, $data);
                $bytes += $length;

                return $length;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = $protocols;
        } else {
            $options[CURLOPT_PROTOCOLS] = $protocols === 'https' ? CURLPROTO_HTTPS : (CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        curl_setopt_array($ch, $options);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $declared = (int) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        $connected = (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0;
        unset($ch);

        if ($abort === 'size' || $errno === 63) { // CURLE_FILESIZE_EXCEEDED
            self::fail("the file at {$url} is larger than {$this->maxBytes} bytes, so it is not an engine build. Nothing was installed.");
        }
        if ($abort === 'write') {
            self::fail('cannot write the download to the folder of the target. Is the disk full? Nothing was installed.');
        }
        if ($errno === 28) { // CURLE_OPERATION_TIMEDOUT
            self::fail($connected
                ? "the download of {$url} took longer than ".self::seconds($this->totalTimeoutMs).' s. Nothing was installed. Try again, or download the file yourself and run codemode-engine-install --from=<file>.'
                : "cannot connect to {$host} within ".self::seconds(min($this->connectTimeoutMs, $remainingMs))." s. Check the network and the proxy settings of this machine, or download {$url} on another machine and run codemode-engine-install --from=<file>.");
        }
        if (in_array($errno, [5, 6, 7], true)) { // no proxy, no DNS answer, no connection
            self::fail("cannot connect to {$host} ({$error}). Check the network and the proxy settings of this machine, or download {$url} on another machine and run codemode-engine-install --from=<file>.");
        }
        if ($errno === 18) { // CURLE_PARTIAL_FILE
            self::fail("the download of {$url} ended early: {$bytes} of {$declared} bytes came. Nothing was installed. Try again.");
        }
        if ($errno !== 0) {
            self::fail("the download of {$url} failed: {$error} (curl error {$errno}). Nothing was installed.");
        }
        if ($status === 200 && $declared >= 0 && $bytes !== $declared) {
            self::fail("the download of {$url} ended early: {$bytes} of {$declared} bytes came. Nothing was installed. Try again.");
        }

        return ['status' => $status, 'location' => is_string($location) && $location !== '' ? $location : null, 'sha256' => hash_final($hash)];
    }

    /**
     * `<engine> --version`, matched: [line, version, protocol], or null.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function engineVersion(string $binary): ?array
    {
        $pipes = [];
        $proc = $this->quiet(function () use ($binary, &$pipes) {
            return proc_open([$binary, '--version'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
        });
        if (! is_resource($proc)) {
            return null;
        }
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        $line = trim($out);

        return preg_match('/^codemode-engine (\S+) protocol (\d+) /', $line, $m) === 1 ? [$line, $m[1], $m[2]] : [$line, '', ''];
    }

    private static function scheme(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME));
    }

    private static function isLoopbackHttp(string $url): bool
    {
        return self::scheme($url) === 'http'
            && in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), ['127.0.0.1', '[::1]', 'localhost'], true);
    }

    private static function seconds(int $ms): string
    {
        return rtrim(rtrim(number_format($ms / 1000, 1, '.', ''), '0'), '.');
    }

    /**
     * Call a file function with no PHP warning. The reason of a warning goes to $lastError, for
     * example " (Permission denied)".
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function quiet(callable $call): mixed
    {
        $this->lastError = '';
        set_error_handler(function (int $type, string $message): bool {
            $reason = trim((string) substr((string) strrchr($message, ':'), 1));
            $this->lastError = $reason === '' ? '' : " ({$reason})";

            return true;
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private static function fail(string $text): never
    {
        throw new RuntimeException($text);
    }
}

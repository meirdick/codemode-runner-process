<?php

declare(strict_types=1);

namespace CodeMode\Process;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\ProgramInput;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;

/**
 * Runs a program in a child process with no permissions: the Rust engine
 * `codemode-engine` (QuickJS-ng). One process for each run. Tool calls go
 * over stdin and stdout as JSON lines (engine protocol 2, PROTOCOL.md).
 *
 * The host treats the engine as untrusted: it checks the run token of each
 * message and enforces every limit again (wall time, tool calls, output,
 * line size), so a forged or broken engine can do no more than the program.
 */
final class ProcessRunner implements CodeRunner
{
    public const DRIVER = 'process';

    /** The command that installs the engine of this package version (rule 15.5). */
    public const INSTALL_COMMAND = 'vendor/bin/codemode-engine-install';

    /** Rule 12.8. */
    public const MAX_STACK_BYTES = 2_097_152;

    /** The default engine path: what codemode-engine-install writes. */
    public static function defaultBinary(): string
    {
        return dirname(__DIR__).'/bin/codemode-engine';
    }

    /**
     * @param  string|null  $binary  the engine; null for bin/codemode-engine of this package
     * @param  int  $startTimeoutMs  the bound of the runner start: spawn until `ready` (rule 8.2)
     * @param  string|null  $workingDirectory  an empty directory of this user; null for a new private directory for each run
     * @param  int  $maxLineBytes  cap of one message line, both directions (rule 8.8)
     * @param  int  $maxDecodeBytes  estimated PHP memory that one decoded message of the engine may take
     */
    public function __construct(
        private readonly ?string $binary = null,
        private readonly int $startTimeoutMs = 5_000,
        private readonly ?string $workingDirectory = null,
        private readonly int $maxLineBytes = 4_194_304,
        private readonly int $maxDecodeBytes = 33_554_432,
    ) {}

    /** The command that installs the engine in a Laravel app with codemode/laravel. */
    public const LARAVEL_INSTALL_COMMAND = 'php artisan codemode:install process --no-interaction';

    /**
     * The engine path, as given. run() refuses a path that is not absolute:
     * it would name another file in each working directory (artisan runs in
     * the app root, a web request in public/).
     */
    public function binary(): string
    {
        return $this->binary ?? self::defaultBinary();
    }

    /** The text of a binary path that is not absolute, for RunnerUnavailable(misconfigured). */
    public static function relativeText(string $binary): string
    {
        return "the engine path must be an absolute path, got \"{$binary}\". A relative path names another file in each working directory (artisan runs in the app root, a web request in public/). Set the key binary (in Laravel: CODEMODE_PROCESS_BINARY) to the absolute path.";
    }

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        $limits ??= new Limits;
        $inputs = ($inputs ?? new RunInputs)->resolve();
        $inputJson = ProgramInput::encode($input);
        if (ProgramInput::tooDeep($inputJson)) {
            return ProgramInput::limit($inputs);
        }
        if (PHP_OS_FAMILY !== 'Linux') {
            // The engine has its sandbox only on Linux (seccomp): no run without it.
            throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, (string) Platform::noBuild(...Platform::current()));
        }
        $binary = $this->binary();
        if (! str_starts_with($binary, '/')) {
            throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, self::relativeText($binary));
        }
        clearstatcache(true, $binary);
        if (! is_file($binary)) {
            // In vendor/, a composer install or a deploy with a new vendor/ removes the engine.
            throw new RunnerUnavailable(self::DRIVER, RunnerFault::NotInstalled, "no engine at {$binary}. Run ".self::INSTALL_COMMAND.' (in a Laravel app: '.self::LARAVEL_INSTALL_COMMAND.').'
                .(str_contains($binary, '/vendor/') ? ' The engine is in vendor/, so a composer install, a package upgrade or a deploy with a new vendor/ removes it: run the install after each composer install.' : ''));
        }
        if (! is_executable($binary)) {
            throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, "the engine at {$binary} is not executable for this user. Make it executable (chmod 755 {$binary}), or install it again: ".self::INSTALL_COMMAND.' (in a Laravel app: '.self::LARAVEL_INSTALL_COMMAND.').');
        }

        // Rule 11.4: one retry of a start fault, after 20 to 50 ms, only before the program started.
        for ($attempt = 1; ; $attempt++) {
            $cwd = $this->workingDirectory();
            $session = new Session($limits, $bridge, bin2hex(random_bytes(16)), $this->maxLineBytes, 'seccomp', $this->maxDecodeBytes);
            $exchange = new Exchange(self::DRIVER, [$binary], $session, $bridge, $limits, $inputs, $this->startTimeoutMs, $this->maxLineBytes, $cwd, inputJson: $inputJson);
            try {
                return $exchange->run($source);
            } catch (RunnerUnavailable $e) {
                if ($attempt > 1 || $session->ready || $e->reason !== RunnerFault::Unreachable) {
                    throw $e;
                }
                usleep(random_int(20_000, 50_000));
            } finally {
                if ($this->workingDirectory === null) {
                    @rmdir($cwd);
                }
            }
        }
    }

    /**
     * The working directory of the child. By default a new private directory
     * for each run, removed after it. A configured directory must be empty,
     * owned by this user, and not writable by others.
     */
    private function workingDirectory(): string
    {
        if ($this->workingDirectory !== null) {
            $dir = $this->workingDirectory;
            clearstatcache(true, $dir);
            $owner = @fileowner($dir);
            $perms = @fileperms($dir);
            $uid = function_exists('posix_geteuid') ? posix_geteuid() : $owner;
            if (is_link($dir) || ! is_dir($dir) || $owner === false || $perms === false) {
                throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, "the working directory does not exist or is a link: {$dir}");
            }
            if ($owner !== $uid || ($perms & 0o022) !== 0) {
                throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, "the working directory must belong to this user and must not be writable by others: {$dir}");
            }
            if (count(scandir($dir) ?: []) > 2) {
                throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, "the working directory must be empty: {$dir}");
            }

            return $dir;
        }

        for ($i = 0; $i < 4; $i++) {
            $dir = sys_get_temp_dir().'/codemode-run-'.bin2hex(random_bytes(8));
            if (@mkdir($dir, 0o700)) {
                @chmod($dir, 0o500);

                return $dir;
            }
        }

        throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, 'cannot create a working directory in '.sys_get_temp_dir());
    }
}

<?php

declare(strict_types=1);

namespace CodeMode\Process;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\RunnerFactory;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use InvalidArgumentException;

/**
 * Builds the process runner from its config block (rules 12.13, 14.6).
 *
 * Keys: `driver` ("process"), `start_timeout_ms` (default 5000), `binary`
 * (the absolute engine path; default bin/codemode-engine of this package).
 * Any other key throws InvalidArgumentException. A key with the value null
 * takes its default, as an absent key does (an env variable that is not set).
 * A `binary` that is not absolute gives RunnerUnavailable(misconfigured).
 *
 * On a platform with no engine build (Platform::noBuild()) make() throws
 * RunnerUnavailable(misconfigured) with a text that names the platform and the
 * runners that work there: always on an OS other than Linux (the engine has no
 * sandbox there), and on Linux when the block names no engine (`binary`).
 */
final class ProcessRunnerFactory implements RunnerFactory
{
    public const KEYS = ['driver', 'start_timeout_ms', 'binary'];

    /**
     * @param  string|null  $os  the OS family; null for this process (tests give another)
     * @param  string|null  $cpu  the CPU; null for this process (tests give another)
     */
    public function __construct(
        private readonly ?string $os = null,
        private readonly ?string $cpu = null,
    ) {}

    /** @param  array<string, mixed>  $config */
    public function make(array $config): CodeRunner
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException("Unknown key \"{$key}\" in the process runner block. Keys: ".implode(', ', self::KEYS).'.');
            }
        }
        if (($config['driver'] ?? null) !== null && $config['driver'] !== ProcessRunner::DRIVER) {
            throw new InvalidArgumentException('The process runner block must have driver "process", got '.var_export($config['driver'], true).'.');
        }
        $binary = $config['binary'] ?? null;
        if ($binary !== null && (! is_string($binary) || $binary === '')) {
            throw new InvalidArgumentException('The process runner key "binary" must be a path, got '.get_debug_type($binary).'.');
        }
        if ($binary !== null && ! str_starts_with($binary, '/')) {
            // One meaning in every process: a relative path depends on the working directory.
            throw new RunnerUnavailable(ProcessRunner::DRIVER, RunnerFault::Misconfigured, ProcessRunner::relativeText($binary));
        }
        [$os, $cpu] = Platform::current();
        $os = $this->os ?? $os;
        $noBuild = Platform::noBuild($os, $this->cpu ?? $cpu);
        if ($noBuild !== null && $os !== 'Linux') {
            throw new RunnerUnavailable(ProcessRunner::DRIVER, RunnerFault::Misconfigured, $noBuild);
        }
        if ($noBuild !== null && $binary === null) {
            throw new RunnerUnavailable(ProcessRunner::DRIVER, RunnerFault::Misconfigured, "{$noBuild} To run an engine that you built for this CPU, set the key binary.");
        }

        return new ProcessRunner(
            binary: $binary,
            startTimeoutMs: self::positiveInt($config, 'start_timeout_ms', 5_000),
        );
    }

    /**
     * An integer of 1 or more, as an int or a string of digits. Null or an absent key: the default.
     *
     * @param  array<string, mixed>  $config
     */
    public static function positiveInt(array $config, string $key, int $default): int
    {
        if (($config[$key] ?? null) === null) {
            return $default;
        }
        $value = $config[$key];
        if (is_string($value) && $value !== '' && ctype_digit($value) && strlen(ltrim($value, '0')) <= 18) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException("The key \"{$key}\" must be an integer of 1 or more, got ".var_export($config[$key], true).'.');
        }

        return $value;
    }
}

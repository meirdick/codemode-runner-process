<?php

declare(strict_types=1);

namespace CodeMode\Process;

/**
 * The platforms of the engine builds. The process runner needs Linux: the sandbox of the
 * engine is a Linux seccomp filter. EngineChecksums lists the builds of this version.
 *
 * bin/codemode-engine-install loads this file without Composer, with EngineChecksums.php.
 */
final class Platform
{
    /** The runners that work on a platform with no engine build: they do not use the engine. */
    public const ELSEWHERE = 'Use the interpreter runner (PHP only) or the Cloudflare runner (remote). The workerd runner and the sandbox runner are tested only on Linux x86_64.';

    /** The CPU name of php_uname('m') in one spelling: x86_64 or aarch64, else as it is. */
    public static function cpu(string $machine): string
    {
        return match (strtolower($machine)) {
            'x86_64', 'amd64', 'x64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => $machine,
        };
    }

    /** @return array{0: string, 1: string} the OS family and the CPU of this process */
    public static function current(): array
    {
        return [PHP_OS_FAMILY, self::cpu(php_uname('m'))];
    }

    /** The OS name for a person to read. */
    public static function osName(string $os): string
    {
        return match ($os) {
            'Darwin' => 'macOS',
            default => $os,
        };
    }

    /**
     * The text for a platform with no engine build of this version, or null when it has one.
     * It names the platform, the builds, and the runners that work there.
     */
    public static function noBuild(string $os, string $cpu): ?string
    {
        $cpu = self::cpu($cpu);
        if (EngineChecksums::assetFor($os, $cpu) !== null) {
            return null;
        }
        $builds = 'Builds: '.implode(', ', self::builds()).'.';
        $head = 'codemode-engine '.EngineChecksums::VERSION.' has no build for '.self::osName($os)." {$cpu}.";
        if ($os !== 'Linux') {
            return "{$head} The process runner needs Linux: the sandbox of the engine is a Linux seccomp filter. {$builds} ".self::ELSEWHERE;
        }

        return "{$head} {$builds} ".self::ELSEWHERE;
    }

    /** @return list<string> the platforms of the musl builds, for example "Linux x86_64" */
    public static function builds(): array
    {
        $builds = [];
        foreach (array_keys(EngineChecksums::SHA256) as $asset) {
            if (preg_match('/^codemode-engine-(.+)-linux-musl$/', $asset, $m) === 1) {
                $builds[] = "Linux {$m[1]}";
            }
        }

        return $builds;
    }
}

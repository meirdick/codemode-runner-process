<?php

declare(strict_types=1);

namespace CodeMode\Process;

/**
 * The engine builds of this package version (rule 15.5). vendor/bin/codemode-engine-install
 * takes only a file with one of these SHA-256 values. engine-rust/build.sh prints the line of a
 * new build (`build.sh --checksums <file>` for a file that is built already);
 * tests/Feature/InstallTest.php fails when bin/ holds another build.
 *
 * The release job (.github/workflows/engine.yml) builds the assets on the tag engine-v<VERSION>
 * and prints the lines for SHA256. Those hashes are pinned here before the package is tagged
 * (DISTRIBUTION.md, "Release order").
 *
 * bin/codemode-engine-install loads this file without Composer, with Platform.php.
 */
final class EngineChecksums
{
    public const VERSION = '0.2.0';

    public const PROTOCOL = 3;

    /**
     * The release downloads of the engine: the release assets of the repository meirdick/codemode.
     * This is the one place of the base URL. It must be https.
     */
    public const RELEASE_BASE = 'https://github.com/meirdick/codemode/releases/download';

    /**
     * Asset name => SHA-256. The hashes of the release assets of the tag engine-v0.2.0, as its
     * release job built and tested them (DISTRIBUTION.md).
     */
    public const SHA256 = [
        'codemode-engine-x86_64-linux-gnu' => 'b5b19a79967e7eeaa38829c13580dc53a87f9f63d3d9f02c4fdeb59ff8b46634',
        'codemode-engine-x86_64-linux-musl' => '5bf80d1294dd48940fcd0fdddd92073ec276ddcb453ad7d265202e7ff77e497e',
    ];

    /** The release tag of this engine version. */
    public static function tag(): string
    {
        return 'engine-v'.self::VERSION;
    }

    /** The download URL of an asset of this version, under $base (default RELEASE_BASE). */
    public static function releaseUrl(string $asset, string $base = self::RELEASE_BASE): string
    {
        return rtrim($base, '/').'/'.self::tag().'/'.$asset;
    }

    /**
     * The asset that the install script takes on a platform, or null when it has no build: the
     * static musl build for the CPU on Linux.
     */
    public static function assetFor(string $os, string $cpu): ?string
    {
        $asset = 'codemode-engine-'.Platform::cpu($cpu).'-linux-musl';

        return $os === 'Linux' && isset(self::SHA256[$asset]) ? $asset : null;
    }

    /** The asset that the install script takes by default on this platform, or null. */
    public static function defaultAsset(): ?string
    {
        return self::assetFor(...Platform::current());
    }

    /** The asset name of a SHA-256 value, or null. */
    public static function assetOf(string $sha256): ?string
    {
        $found = array_search(strtolower($sha256), self::SHA256, true);

        return is_string($found) ? $found : null;
    }
}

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
    public const VERSION = '0.1.0';

    public const PROTOCOL = 2;

    /**
     * The release downloads of the engine: the release assets of the repository meirdick/codemode.
     * This is the one place of the base URL. It must be https.
     */
    public const RELEASE_BASE = 'https://github.com/meirdick/codemode/releases/download';

    /**
     * Asset name => SHA-256. The hashes of the release assets of the tag engine-v0.1.0, as its
     * release job built and tested them (DISTRIBUTION.md).
     */
    public const SHA256 = [
        'codemode-engine-x86_64-linux-gnu' => '708e9f4356da65c07b444d5861995bd6d95cfda3de7055d10ffea4b5efb89e24',
        'codemode-engine-x86_64-linux-musl' => '1038ba2fb628b6ad1a63cd0cee55ae46ff093ec22cd0e75ede7de472fa7e169a',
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

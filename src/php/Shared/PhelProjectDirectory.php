<?php

declare(strict_types=1);

namespace Phel\Shared;

use function is_string;
use function strlen;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;

/**
 * Owns the per-project `.phel/` directory: creates it on demand, seeds a
 * `.gitignore` so consumers never see the directory in `git status`, and
 * resolves the effective location (overridable via `PHEL_DIR` env var or
 * `PhelConfig::withPhelDir()`). Pattern borrowed from pytest / mypy / ruff.
 *
 * Best-effort: never throws. On read-only filesystems or sandboxed runners
 * the helper silently no-ops and returns the path it would have created;
 * downstream writes surface the real OS error at their actual call site.
 */
final class PhelProjectDirectory
{
    public const string DIRECTORY_NAME = '.phel';

    public const string DIR_ENV = 'PHEL_DIR';

    public const string CACHE_DIR_ENV = 'PHEL_CACHE_DIR';

    public const string OPCACHE_DIRECTORY_NAME = 'opcache';

    private const string GITIGNORE_FILENAME = '.gitignore';

    private const string GITIGNORE_CONTENT = "# Created automatically by Phel.\n*\n";

    /** @var array<string, string> state directory by project root, for a root whose state is not in it */
    private static array $elsewhere = [];

    /** @var array<string, true> project roots where a cache alone creates no `.phel/` */
    private static array $clean = [];

    /**
     * Best-effort: creates the resolved state directory if missing and seeds
     * `.gitignore` once. Returns the path even when creation failed.
     */
    public static function ensure(string $projectRoot): string
    {
        $dir = self::path($projectRoot);

        if (!is_dir($dir)) {
            @mkdir($dir, 0o755, true);
        }

        $gitignore = $dir . DIRECTORY_SEPARATOR . self::GITIGNORE_FILENAME;
        if (is_dir($dir) && !file_exists($gitignore)) {
            @file_put_contents($gitignore, self::GITIGNORE_CONTENT, LOCK_EX);
        }

        return $dir;
    }

    /**
     * Absolute path to `<resolvedDir>/<subpath>`. Resolution order:
     * `PHEL_DIR` env var → caller-provided override → `<projectRoot>/.phel`.
     * Subpath segments are joined with `/`; an empty subpath returns the
     * directory itself.
     */
    public static function path(string $projectRoot, string $subpath = '', string $configuredDir = ''): string
    {
        $base = self::resolveBase($projectRoot, $configuredDir);

        return $subpath === ''
            ? $base
            : $base . DIRECTORY_SEPARATOR . ltrim($subpath, '/\\');
    }

    /**
     * Absolute path to the OPcache file cache that `bin/phel` points
     * `opcache.file_cache` at.
     *
     * Deliberately ignores `PhelConfig::withPhelDir()`: the CLI resolves this
     * path before any config is loaded, so only `PHEL_DIR` can move it, and a
     * caller reading the config would clear a directory nothing writes to.
     */
    public static function opcachePath(string $projectRoot): string
    {
        return self::path($projectRoot, self::OPCACHE_DIRECTORY_NAME);
    }

    /**
     * Resolve a config-supplied path string against the project root,
     * rewriting `.phel/...` prefixes through the active state directory.
     * Used by `BuildConfig::getCacheDir` and `CommandConfig::getErrorLogFile`
     * so `PHEL_DIR` / `withPhelDir()` relocates derived paths automatically.
     */
    public static function resolve(string $projectRoot, string $configPath, string $configuredDir = ''): string
    {
        if ($configPath === '') {
            return '';
        }

        if (self::isAbsolutePath($configPath)) {
            return $configPath;
        }

        $prefix = self::DIRECTORY_NAME . DIRECTORY_SEPARATOR;
        if (str_starts_with($configPath, $prefix) || str_starts_with($configPath, self::DIRECTORY_NAME . '/')) {
            $sub = substr($configPath, strlen(self::DIRECTORY_NAME) + 1);
            return self::path($projectRoot, $sub, $configuredDir);
        }

        if ($configPath === self::DIRECTORY_NAME) {
            return self::path($projectRoot, '', $configuredDir);
        }

        return rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . $configPath;
    }

    /**
     * Effective build-cache directory: `PHEL_CACHE_DIR` env var wins outright,
     * otherwise the configured `cache-dir` is resolved through the active
     * state directory.
     *
     * Single source for every config that exposes a cache directory, so the
     * intermediate-artifact cache and the build cache cannot drift apart (and
     * are cleared together).
     */
    public static function resolveCacheDir(string $projectRoot, string $configuredCacheDir, string $configuredDir = ''): string
    {
        return self::cacheDirOverride() ?? self::resolve($projectRoot, $configuredCacheDir, $configuredDir);
    }

    /**
     * The `PHEL_CACHE_DIR` value that beats the configured `cache-dir`, or
     * null when it is unset or empty.
     *
     * @internal
     */
    public static function cacheDirOverride(): ?string
    {
        return self::envValue(self::CACHE_DIR_ENV);
    }

    /**
     * The `PHEL_DIR` value that beats the configured `phel-dir`, or null when
     * it is unset or empty.
     *
     * @internal
     */
    public static function dirOverride(): ?string
    {
        return self::envValue(self::DIR_ENV);
    }

    /**
     * Keeps the state of `$projectRoot` in `$dir` for this process only.
     * `PHEL_DIR` would also reach every process a program starts, and move the
     * state of a project one of them works in.
     *
     * @internal
     */
    public static function keepElsewhere(string $projectRoot, string $dir): void
    {
        self::$elsewhere[self::spelling($projectRoot)] = $dir;
        self::leaveClean($projectRoot);
    }

    /**
     * For a command such as `--version` or `list`, which has nothing to keep.
     *
     * @internal
     */
    public static function leaveClean(string $projectRoot): void
    {
        self::$clean[self::spelling($projectRoot)] = true;
    }

    /**
     * @internal
     */
    public static function staysClean(string $projectRoot): bool
    {
        return isset(self::$clean[self::spelling($projectRoot)]);
    }

    /**
     * @internal
     */
    public static function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }

        if (str_starts_with($path, 'phar://')) {
            return true;
        }

        return (bool) preg_match('~^[A-Za-z]:[\\\\/]~', $path);
    }

    private static function envValue(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function resolveBase(string $projectRoot, string $configuredDir): string
    {
        $elsewhere = self::$elsewhere === [] ? null : self::$elsewhere[self::spelling($projectRoot)] ?? null;
        $candidate = self::dirOverride()
            ?? ($configuredDir !== '' ? $configuredDir : $elsewhere ?? self::DIRECTORY_NAME);

        if (self::isAbsolutePath($candidate)) {
            return rtrim($candidate, '/\\');
        }

        return rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . $candidate;
    }

    /**
     * One spelling per directory: `/a/b`, `/a/b/` and `/a/b/.` are the same.
     */
    private static function spelling(string $projectRoot): string
    {
        return realpath($projectRoot) ?: rtrim($projectRoot, '/\\');
    }
}

<?php

declare(strict_types=1);

namespace Phel\Shared\Performance;

use function preg_match;

/**
 * @internal
 * Builds the `-d` CLI flags that make a spawned PHP process share a compiled-code
 * cache with its siblings through an on-disk OPcache file cache.
 *
 * Parallel test workers each `require` the same compiled `.php` stdlib; with CLI
 * OPcache off (the default) every worker re-parses them. Pointing the pool at one
 * file cache lets worker N reuse what worker 1 compiled. The JIT is turned off:
 * with it on OPcache writes no file cache, and a php.ini that enables it would
 * reach every worker once `opcache.enable_cli` is set.
 *
 * Pure: callers pass OPcache availability and the resolved cache dir so it stays
 * trivially testable. Returns no flags (plain workers) when OPcache is absent or
 * no cache dir is available — PHP aborts at startup if `opcache.file_cache` is an
 * empty/missing path, so degrading is safer than emitting a half-set flag.
 */
final class OpcacheWorkerFlags
{
    /**
     * @return list<string> `-d` flag pairs, or an empty list to spawn plain workers
     */
    public static function forFileCache(bool $opcacheLoaded, string $fileCacheDir): array
    {
        if (!$opcacheLoaded || $fileCacheDir === '') {
            return [];
        }

        return [
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.file_cache=' . self::iniValue($fileCacheDir),
            '-d', 'opcache.jit=disable',
        ];
    }

    /**
     * PHP reads what follows `-d` as ini syntax, where the `~` of a short
     * Windows path (`C:\Users\RUNNER~1`) is an operator. It adds the quotes
     * itself only to a value that starts with neither a letter nor a digit, as
     * a POSIX path does.
     */
    private static function iniValue(string $path): string
    {
        return preg_match('/^[A-Za-z0-9]/', $path) === 1 ? '"' . $path . '"' : $path;
    }
}

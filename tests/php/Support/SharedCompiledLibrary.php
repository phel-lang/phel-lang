<?php

declare(strict_types=1);

namespace PhelTest\Support;

use function basename;
use function copy;
use function dirname;
use function getenv;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function uniqid;

/**
 * The compiled files of `phel.core` for tests that give each project a cache of
 * its own. A compiled file is right for the sources or not used, so a test can
 * take those of an earlier one of its worker, and saves seconds.
 */
final class SharedCompiledLibrary
{
    /**
     * @param string $cacheDirectory of the project, which does not have to exist
     */
    public static function copyTo(string $cacheDirectory): void
    {
        $shared = self::directory();
        if ($shared !== null) {
            self::copy($shared, $cacheDirectory);
        }
    }

    public static function keepFrom(string $cacheDirectory): void
    {
        $shared = self::directory();
        if ($shared !== null) {
            self::copy($cacheDirectory, $shared);
        }
    }

    /**
     * Only a worker of a parallel run has one.
     */
    private static function directory(): ?string
    {
        $directory = getenv('PHEL_TEST_SHARED_CACHE_DIR');

        return $directory === false || $directory === '' ? null : $directory . '/library';
    }

    private static function copy(string $from, string $to): void
    {
        foreach (['', '/build'] as $kind) {
            foreach ((array) glob($from . $kind . '/compiled/phel.core__*.php') as $file) {
                $target = $to . $kind . '/compiled/' . basename((string) $file);
                if (is_file($target)) {
                    continue;
                }

                if (!is_dir(dirname($target))) {
                    @mkdir(dirname($target), 0o700, true);
                }

                $unique = $target . '.' . uniqid('', true);
                copy((string) $file, $unique);
                rename($unique, $target);
            }
        }
    }
}

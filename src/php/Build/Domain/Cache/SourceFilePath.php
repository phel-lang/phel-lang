<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Cache;

use function basename;
use function dirname;
use function realpath;
use function rtrim;
use function str_contains;
use function str_replace;

use const PHP_OS_FAMILY;

/**
 * @internal
 */
final class SourceFilePath
{
    private function __construct() {}

    public static function normalize(string $sourcePath, bool $windows = PHP_OS_FAMILY === 'Windows'): string
    {
        if (str_contains($sourcePath, '://')) {
            // realpath() does not resolve a path inside a PHAR. On Windows a
            // directory scan joins one with `\` and `(load ...)` with `/`.
            return $windows ? str_replace('\\', '/', $sourcePath) : $sourcePath;
        }

        return rtrim(self::directoryPath(dirname($sourcePath)), '/\\') . DIRECTORY_SEPARATOR . basename($sourcePath);
    }

    private static function directoryPath(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved !== false) {
            return $resolved;
        }

        $parent = dirname($path);
        if ($parent === $path) {
            return $path;
        }

        $parent = self::directoryPath($parent);
        return match (basename($path)) {
            '.' => $parent,
            '..' => dirname($parent),
            default => rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($path),
        };
    }
}

<?php

declare(strict_types=1);

namespace Phel\Run\Application;

use function dirname;
use function strlen;

/**
 * @internal
 */
final class ReportFile
{
    public static function canWrite(string $path): bool
    {
        $localPath = preg_replace('~^file://(?:localhost)?(?=/)~i', '', $path) ?? $path;
        if (str_contains($localPath, '://')) {
            return true;
        }

        if (DIRECTORY_SEPARATOR === '\\' && preg_match('~^/[a-z]:/~i', $localPath)) {
            $localPath = substr($localPath, 1);
        }

        $parent = dirname($localPath);
        return @is_dir($parent) && !@is_dir($path) && @is_writable(@file_exists($path) ? $path : $parent);
    }

    public static function write(string $path, string $contents): bool
    {
        return @file_put_contents($path, $contents) === strlen($contents);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Shared;

use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * Whether a file lies under a directory, compared as strings: callers resolve
 * real paths first when they need to. A backslash counts as a separator on
 * every OS, since `realpath` and directory scans return one on Windows. Windows
 * also compares case-insensitively and drops the `\\?\` long-path prefix.
 *
 * @internal
 */
final class PathContainment
{
    public static function isUnder(string $path, string $directory, bool $windows = PHP_OS_FAMILY === 'Windows'): bool
    {
        return self::relativeTo($path, $directory, $windows) !== null;
    }

    /**
     * `$path` relative to `$directory` with `/` separators: '' for the
     * directory itself, null when `$path` lies outside it.
     */
    public static function relativeTo(string $path, string $directory, bool $windows = PHP_OS_FAMILY === 'Windows'): ?string
    {
        if ($path === '' || $directory === '') {
            return null;
        }

        $path = self::normalize($path, $windows);
        $root = rtrim(self::normalize($directory, $windows), '/');

        $comparablePath = $windows ? strtolower($path) : $path;
        $comparableRoot = $windows ? strtolower($root) : $root;

        if (rtrim($comparablePath, '/') === $comparableRoot) {
            return '';
        }

        if (!str_starts_with($comparablePath, $comparableRoot . '/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }

    private static function normalize(string $path, bool $windows): string
    {
        $path = str_replace('\\', '/', $path);
        if (!$windows) {
            return $path;
        }

        if (str_starts_with(strtolower($path), '//?/unc/')) {
            return '//' . substr($path, 8);
        }

        if (str_starts_with($path, '//?/')) {
            return substr($path, 4);
        }

        return $path;
    }
}

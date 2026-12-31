<?php

declare(strict_types=1);

namespace Phel\Shared;

use function array_any;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * Whether a file lies under a directory or its path contains a part, compared
 * as strings: callers resolve real paths first when they need to. On Windows a
 * backslash is a separator, letters compare case-insensitively (ASCII only)
 * and the `\\?\` long-path prefix is dropped. On other systems a backslash is
 * part of a file name.
 *
 * @internal
 */
final readonly class PathContainment
{
    public function __construct(
        private bool $windows = PHP_OS_FAMILY === 'Windows',
    ) {}

    public function isUnder(string $path, string $directory): bool
    {
        return $this->relativeTo($path, $directory) !== null;
    }

    /**
     * @param list<string> $directories
     */
    public function isUnderAny(string $path, array $directories): bool
    {
        return array_any($directories, fn(string $directory): bool => $this->isUnder($path, $directory));
    }

    /**
     * `$path` relative to `$directory`: '' for the directory itself, null when
     * `$path` lies outside it. On Windows the result uses `/` separators.
     */
    public function relativeTo(string $path, string $directory): ?string
    {
        if ($path === '' || $directory === '') {
            return null;
        }

        $path = $this->normalize($path);
        $root = rtrim($this->normalize($directory), '/');

        $comparablePath = $this->windows ? strtolower($path) : $path;
        $comparableRoot = $this->windows ? strtolower($root) : $root;

        if (rtrim($comparablePath, '/') === $comparableRoot) {
            return '';
        }

        if (!str_starts_with($comparablePath, $comparableRoot . '/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }

    /**
     * Whether `$part` occurs in `$path`, such as `src/scratch.phel` from a
     * config file, which is written with `/` on every system.
     */
    public function contains(string $path, string $part): bool
    {
        return str_contains($this->comparable($path), $this->comparable($part));
    }

    /**
     * One spelling per place, so a caller can normalise each path once and compare many times.
     */
    public function comparable(string $path): string
    {
        return $this->windows ? strtolower($this->normalize($path)) : $path;
    }

    private function normalize(string $path): string
    {
        if (!$this->windows) {
            return $path;
        }

        $path = str_replace('\\', '/', $path);
        if (str_starts_with(strtolower($path), '//?/unc/')) {
            return '//' . substr($path, 8);
        }

        if (str_starts_with($path, '//?/')) {
            return substr($path, 4);
        }

        return $path;
    }
}

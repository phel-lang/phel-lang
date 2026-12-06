<?php

declare(strict_types=1);

namespace Phel\Formatter\Domain;

use Phel\Shared\PathContainment;

use function fnmatch;
use function getcwd;
use function is_string;
use function preg_replace;
use function str_replace;

use const FNM_NOESCAPE;

/**
 * The paths `phel format` leaves alone: `--exclude` globs and the
 * `format-exclude` config key, unioned. A pattern is `fnmatch`ed against the
 * path as it was discovered and against the same path relative to the
 * working directory, so `src/gen/*` skips a generated tree whether `phel
 * format` was given `src` or an absolute path. `*` spans directories, as it
 * does for `phel lint`'s exclude, so `src/*_data.phel` reaches any depth.
 * A leading `./`, as in a path found from `.`, is dropped for the relative
 * match. On Windows both separators match: pattern and path compare with `/`.
 *
 * @internal
 */
final readonly class ExcludePatterns
{
    /**
     * @param list<string> $patterns
     */
    public function __construct(
        private array $patterns,
        private string $workingDirectory,
        private bool $windows = PHP_OS_FAMILY === 'Windows',
    ) {}

    /**
     * @param list<string> $patterns
     */
    public static function fromWorkingDirectory(array $patterns): self
    {
        $cwd = getcwd();

        return new self($patterns, is_string($cwd) ? $cwd : '');
    }

    public function matches(string $path): bool
    {
        if ($this->patterns === []) {
            return false;
        }

        $asFound = $this->withSlashes($path);
        $relative = new PathContainment($this->windows)->relativeTo($path, $this->workingDirectory)
            ?? $this->withoutLeadingDotSegments($asFound);
        foreach ($this->patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }

            $pattern = $this->withSlashes($pattern);
            if (fnmatch($pattern, $asFound, FNM_NOESCAPE) || fnmatch($pattern, $relative, FNM_NOESCAPE)) {
                return true;
            }
        }

        return false;
    }

    private function withoutLeadingDotSegments(string $path): string
    {
        return preg_replace('#^(?:\./+)+#', '', $path) ?? $path;
    }

    private function withSlashes(string $path): string
    {
        return $this->windows ? str_replace('\\', '/', $path) : $path;
    }
}

<?php

declare(strict_types=1);

namespace Phel\Lint\Application;

use Phel\Lint\Domain\Exception\LintSourceException;
use Phel\Shared\PhelFiles;
use UnexpectedValueException;

/**
 * Expands a mix of files and directories on the CLI into a deduplicated
 * flat list of `.phel` and `.cljc` file paths. Directories are walked recursively.
 *
 * @internal
 */
final class FileCollector
{
    /**
     * @param list<string> $paths
     *
     * @throws LintSourceException when a listed directory cannot be walked
     *
     * @return list<string>
     */
    public function collect(array $paths): array
    {
        // An unreadable directory yields no files, and a lint run over zero
        // files reports "no issues" and exits 0. Raising keeps this symmetric
        // with an unreadable *file*, which already raises LintSourceException.
        return $this->inLoadOrder(PhelFiles::inPaths(
            $paths,
            static fn(string $directory, UnexpectedValueException $exception): never => throw LintSourceException::cannotWalkDirectory($directory, $exception),
        ));
    }

    /**
     * Sorted, so the run reads the same on every filesystem, with the files
     * that join a namespace through `in-ns` last: a `load` pulls them in, and
     * their loader has to be read first, as at runtime.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function inLoadOrder(array $files): array
    {
        sort($files);
        $parts = array_values(array_filter($files, $this->joinsNamespace(...)));

        return [...array_values(array_diff($files, $parts)), ...$parts];
    }

    private function joinsNamespace(string $file): bool
    {
        $head = (string) @file_get_contents($file, length: 4096);

        return preg_match('/\A(?:\s|;[^\n]*)*\(in-ns\b/', $head) === 1;
    }
}

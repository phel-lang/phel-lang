<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\PathContainment;
use Phel\Shared\PhelFiles;
use UnexpectedValueException;

use function preg_match;

/**
 * Stateless helper that yields every `.phel` file under a directory tree.
 * Returns an empty iterable if the directory cannot be opened.
 *
 * @internal
 */
final class PhelFileIterator
{
    /**
     * @param list<string> $excludedPrefixes absolute paths whose subtrees are skipped
     *
     * @return iterable<string>
     */
    public static function iterate(string $directory, array $excludedPrefixes = [], PathContainment $paths = new PathContainment()): iterable
    {
        try {
            $files = PhelFiles::under($directory);
        } catch (UnexpectedValueException) {
            return;
        }

        foreach ($files as $file) {
            if ($paths->isUnderAny($file, $excludedPrefixes)) {
                continue;
            }

            yield $file;
        }
    }

    /**
     * Whether {@see self::iterate()} gives the file once it is on the disk.
     *
     * @param list<string> $excludedPrefixes absolute paths whose subtrees are skipped
     */
    public static function covers(string $directory, string $file, array $excludedPrefixes = [], PathContainment $paths = new PathContainment()): bool
    {
        return preg_match('/\.phel$/i', $file) === 1
            && $paths->isUnder($file, $directory)
            && !$paths->isUnderAny($file, $excludedPrefixes);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Shared;

use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use UnexpectedValueException;

use function is_array;
use function is_dir;
use function is_file;
use function realpath;

/**
 * The `.phel` files that a tool reads from the paths it was given.
 *
 * @internal
 */
final class PhelFiles
{
    /**
     * Files and directories, walked recursively, to a list without repeats. A
     * path that does not exist is left out.
     *
     * @param list<string>                                     $paths
     * @param Closure(string, UnexpectedValueException): never $onUnreadable takes a listed directory that cannot be walked
     *
     * @return list<string>
     */
    public static function inPaths(array $paths, Closure $onUnreadable): array
    {
        $files = [];
        foreach ($paths as $path) {
            $real = realpath($path);
            if ($real === false) {
                continue;
            }

            if (is_file($real)) {
                $files[$real] = $real;
                continue;
            }

            if (!is_dir($real)) {
                continue;
            }

            try {
                $found = self::under($real);
            } catch (UnexpectedValueException $unexpectedValueException) {
                $onUnreadable($real, $unexpectedValueException);
            }

            foreach ($found as $file) {
                $files[$file] = $file;
            }
        }

        return array_values($files);
    }

    /**
     * @throws UnexpectedValueException at once when the directory cannot be opened, and while
     *                                  iterating when a directory below it cannot
     *
     * @return iterable<string>
     */
    public static function under(string $directory): iterable
    {
        return self::walk($directory, 0);
    }

    /**
     * As {@see self::under()}, but leaves out a directory below that cannot be opened.
     *
     * @throws UnexpectedValueException when the directory itself cannot be opened
     *
     * @return iterable<string>
     */
    public static function readableUnder(string $directory): iterable
    {
        return self::walk($directory, RecursiveIteratorIterator::CATCH_GET_CHILD);
    }

    /**
     * @param 0|RecursiveIteratorIterator::CATCH_GET_CHILD $flags
     *
     * @return iterable<string>
     */
    private static function walk(string $directory, int $flags): iterable
    {
        return self::paths(new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory), flags: $flags),
            '/^.+\.phel$/i',
            RegexIterator::GET_MATCH,
        ));
    }

    /**
     * @param iterable<mixed> $matches
     *
     * @return iterable<string>
     */
    private static function paths(iterable $matches): iterable
    {
        foreach ($matches as $match) {
            if (is_array($match) && isset($match[0])) {
                yield ScalarCoercion::toString($match[0]);
            }
        }
    }
}

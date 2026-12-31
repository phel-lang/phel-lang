<?php

declare(strict_types=1);

namespace Phel\Shared;

use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use UnexpectedValueException;

use function file_get_contents;
use function is_array;
use function is_dir;
use function is_file;
use function is_readable;
use function preg_match;
use function realpath;

/**
 * The Phel files that a tool reads from the paths it was given.
 *
 * @internal
 */
final class PhelFiles
{
    /**
     * Files and directories, walked recursively, to a list without repeats. A
     * path that does not exist is left out. So is a `.cljc` in a directory that
     * does not start with a namespace, since it belongs to another Clojure.
     *
     * @param list<string>                                     $paths
     * @param Closure(string, UnexpectedValueException): never $onUnreadable takes a listed directory when it, or one below it, cannot be opened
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
                foreach (self::walk($real, 0, '/^.+\.(phel|cljc)$/i') as $file) {
                    if (preg_match('/\.cljc$/i', $file) !== 1 || !is_readable($file) || self::startsWithNsForm($file)) {
                        $files[$file] = $file;
                    }
                }
            } catch (UnexpectedValueException $unexpectedValueException) {
                $onUnreadable($real, $unexpectedValueException);
            }
        }

        return array_values($files);
    }

    public static function startsWithNsForm(string $file): bool
    {
        return preg_match('/^(?:#![^\n]*\n)?(?:[\s,]++|;[^\n]*+(?:\n|$))*+\((?:in-)?ns[\s)]/', (string) @file_get_contents($file)) === 1;
    }

    /**
     * The `.phel` files below a directory.
     *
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
    private static function walk(string $directory, int $flags, string $pattern = '/^.+\.phel$/i'): iterable
    {
        return self::paths(new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory), flags: $flags),
            $pattern,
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

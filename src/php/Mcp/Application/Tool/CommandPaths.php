<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function getcwd;
use function is_dir;
use function realpath;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/**
 * Paths an agent passes to a tool. Each must exist inside the project
 * directory (the server's working directory), symlinks resolved, so a tool
 * never reads or runs a file outside the project. A path starting with `-`
 * is refused: it would reach the child as an option.
 *
 * @internal
 */
final class CommandPaths
{
    /**
     * @param bool $expandDirectories replace a directory with the `.phel` files under it,
     *                                for a command that takes files only (`phel test`)
     *
     * @return list<string>
     */
    public static function fromArguments(
        ToolArguments $arguments,
        string $name,
        bool $required,
        bool $expandDirectories = false,
    ): array {
        $paths = $required ? $arguments->requiredStringList($name) : $arguments->optionalStringList($name);
        $resolved = [];
        foreach ($paths as $path) {
            if (str_starts_with($path, '-')) {
                throw new InvalidToolArgumentException(sprintf(
                    'Argument "%s" holds "%s", which starts with "-"; write it as "./%s".',
                    $name,
                    $path,
                    $path,
                ));
            }

            $real = self::insideProject($path, $name);
            if ($expandDirectories && is_dir($real)) {
                $files = self::phelFiles($real);
                if ($files === []) {
                    throw new InvalidToolArgumentException(sprintf('Argument "%s": "%s" holds no .phel file.', $name, $path));
                }

                $resolved = [...$resolved, ...$files];
            } else {
                $resolved[] = $path;
            }
        }

        return $resolved;
    }

    /**
     * The real path of `$path`, which must exist inside the project directory.
     */
    public static function insideProject(string $path, string $name): string
    {
        $root = realpath(getcwd() ?: '.');
        $real = realpath($path);
        if ($real === false) {
            throw new InvalidToolArgumentException(sprintf('Argument "%s": "%s" does not exist.', $name, $path));
        }

        if ($root === false || ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
            throw new InvalidToolArgumentException(sprintf(
                'Argument "%s": "%s" is outside the project directory; pass a path inside it.',
                $name,
                $path,
            ));
        }

        return $real;
    }

    /**
     * A symlink under the directory may point outside the project: it is skipped.
     *
     * @return list<string>
     */
    private static function phelFiles(string $directory): array
    {
        $root = realpath(getcwd() ?: '.');
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.phel')) {
                continue;
            }

            $real = $file->getRealPath();
            if ($root !== false && $real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                $files[] = $real;
            }
        }

        sort($files);

        return $files;
    }
}

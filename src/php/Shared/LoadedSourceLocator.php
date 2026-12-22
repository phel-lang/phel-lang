<?php

declare(strict_types=1);

namespace Phel\Shared;

use Closure;
use Phel\Lang\LoadClasspath;

use function dirname;
use function is_file;
use function ltrim;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;

/**
 * Finds the file that a `(load path)` form names. A program, a build, a built
 * app, the linter and the editor all ask here, so they take the same one.
 *
 * What is loaded belongs to the namespace, so the directory of the file with the
 * `ns` form comes first: a copy of a namespace takes the copies of its parts.
 * Then come the source directories, in their order, and at last the directory of
 * the file that asks.
 *
 * @internal
 */
final readonly class LoadedSourceLocator
{
    /** @var Closure(): list<string> */
    private Closure $sourceDirectories;

    /**
     * @param (Closure(): list<string>)|null $sourceDirectories asked for when a file is not beside its namespace
     */
    public function __construct(
        ?Closure $sourceDirectories = null,
        private Munge $munge = new Munge(),
    ) {
        $this->sourceDirectories = $sourceDirectories ?? LoadClasspath::read(...);
    }

    /**
     * @param string|null  $directory  of the file with the `ns` form, null when that did not run, as at a prompt
     * @param string|null  $callerFile the file with the `load` form
     * @param list<string> $extensions the first one wins
     */
    public function locate(
        string $namespace,
        string $path,
        ?string $directory,
        ?string $callerFile = null,
        array $extensions = ['.phel'],
    ): ?string {
        foreach ($this->candidates($namespace, $path, $directory, $callerFile) as $candidate) {
            foreach ($extensions as $extension) {
                if (is_file($candidate . $extension)) {
                    return $candidate . $extension;
                }
            }
        }

        return null;
    }

    /**
     * @return iterable<string>
     */
    private function candidates(string $namespace, string $path, ?string $directory, ?string $callerFile): iterable
    {
        $namespaceDirectory = $this->directoryOf($namespace);
        $isFromRoot = str_starts_with($path, '/');
        $path = '/' . ltrim($path, '/');

        if ($directory !== null) {
            $first = $isFromRoot ? $this->rootAbove($directory, $namespaceDirectory) : $directory;
            if ($first !== null) {
                yield $first . $path;
            }
        }

        foreach (($this->sourceDirectories)() as $sourceDirectory) {
            if (!$isFromRoot) {
                yield $sourceDirectory . $namespaceDirectory . $path;
            }

            // The source directory can stand for the first part of the namespace.
            yield $sourceDirectory . $path;
        }

        foreach ([$directory, $callerFile === null ? null : dirname($callerFile)] as $last) {
            if ($last !== null) {
                yield $last . $path;
                yield $last . $namespaceDirectory . $path;
            }
        }
    }

    /**
     * The directory that the namespaces are in: `/src` for `/src/app` and
     * `app.main`. Null when the file is not where its namespace says.
     */
    private function rootAbove(string $directory, string $namespaceDirectory): ?string
    {
        return str_ends_with(str_replace('\\', '/', $directory), $namespaceDirectory)
            ? substr($directory, 0, strlen($directory) - strlen($namespaceDirectory))
            : null;
    }

    /**
     * `/app/site` for `app.site.main`, and '' for `main`.
     */
    private function directoryOf(string $namespace): string
    {
        $path = '/' . str_replace('\\', '/', $this->munge->encodePhpNs($namespace));

        return substr($path, 0, (int) strrpos($path, '/'));
    }
}

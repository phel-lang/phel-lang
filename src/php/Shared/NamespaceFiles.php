<?php

declare(strict_types=1);

namespace Phel\Shared;

use function array_find_key;
use function dirname;
use function realpath;
use function strrpos;
use function substr;

/**
 * The files of the namespaces in this process: where the one with the `ns` form
 * is, and what a build has loaded besides it.
 *
 * @internal
 */
final class NamespaceFiles
{
    /** @var array<string, string> by namespace */
    private static array $directories = [];

    /** @var array<string, bool> by namespace */
    private static array $built = [];

    /** @var array<string, array<string, string>> by namespace and path */
    private static array $loads = [];

    /** @var array<string, true> by namespace */
    private static array $incomplete = [];

    /**
     * Call it when the file with the `ns` form starts to run.
     *
     * @param bool $isBuilt whether that comes from a build, which has all that it loads
     */
    public static function start(string $namespace, string $directory, bool $isBuilt = false): void
    {
        $namespace = Munge::canonicalNs($namespace);
        self::$directories[$namespace] = $directory;
        self::$built[$namespace] = $isBuilt;
        unset(self::$incomplete[$namespace]);
    }

    /**
     * Call it when the first load of a namespace stops with an error and the
     * process goes on, as at a prompt. The next `require` tries again then.
     */
    public static function noteIncomplete(string $namespace): void
    {
        self::$incomplete[Munge::canonicalNs($namespace)] = true;
    }

    public static function isIncomplete(string $namespace): bool
    {
        return isset(self::$incomplete[Munge::canonicalNs($namespace)]);
    }

    public static function isBuilt(string $namespace): bool
    {
        return self::$built[Munge::canonicalNs($namespace)] ?? false;
    }

    public static function directoryOf(string $namespace): ?string
    {
        return self::$directories[Munge::canonicalNs($namespace)] ?? null;
    }

    /**
     * @param string      $path       as it is written in the `(load path)` form
     * @param string|null $callerFile the file with that form
     */
    public static function noteLoad(string $namespace, string $path, string $file, ?string $callerFile): void
    {
        $namespace = Munge::canonicalNs($namespace);
        if ($callerFile !== null && $file === dirname($callerFile) . '/' . $path . '.phel') {
            $path = self::directoryOfLoad($namespace, $callerFile) . $path;
        }

        self::$loads[$namespace][$path] = $file;
    }

    /**
     * @return array<string, string> the files by their path from the file with the `ns` form, or from the root with a leading `/`
     */
    public static function loadsOf(string $namespace): array
    {
        return self::$loads[Munge::canonicalNs($namespace)] ?? [];
    }

    public static function forgetLoads(): void
    {
        self::$loads = [];
    }

    /**
     * A file that is found beside another loaded one stays beside it.
     */
    private static function directoryOfLoad(string $namespace, string $callerFile): string
    {
        $callerFile = realpath($callerFile) ?: $callerFile;
        $path = array_find_key(
            self::$loads[$namespace] ?? [],
            static fn(string $file): bool => (realpath($file) ?: $file) === $callerFile,
        );

        return $path === null ? '' : substr($path, 0, (int) strrpos('/' . $path, '/'));
    }
}

<?php

declare(strict_types=1);

namespace Phel\Shared\Performance;

use Phel\Shared\CurrentUser;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\ProjectRootResolver;

use function array_slice;
use function basename;
use function dirname;
use function filemtime;
use function fileowner;
use function getenv;
use function glob;
use function hash;
use function in_array;
use function is_dir;
use function is_string;
use function is_writable;
use function mkdir;
use function preg_match;
use function rmdir;
use function rtrim;
use function str_starts_with;
use function time;
use function touch;

use const GLOB_ONLYDIR;
use const PHP_OS_FAMILY;

/**
 * Where `phel eval` and a script started by its path keep their state outside
 * a project. Both work in any directory, where a `.phel/` would be litter.
 *
 * Every directory gets a state directory of its own, as it would with a
 * `.phel/`: caches are keyed by namespace, and two directories can each hold a
 * different `tool.phel`.
 *
 * @internal
 */
final class UserStateDirectory
{
    private const string DIRECTORY_NAME = 'phel';

    /** `cache:clear` is here to clear what the other two keep. */
    private const array COMMANDS = ['eval', 'e', 'cache:clear'];

    private const int UNUSED_AFTER_SECONDS = 30 * 86_400;

    /**
     * @param list<string> $argv the `phel` script first
     *
     * @return string|null null when the state belongs in `<projectRoot>/.phel`
     */
    public static function forInvocation(array $argv, string $projectRoot): ?string
    {
        if (PhelProjectDirectory::dirOverride() !== null
            || !self::runsAnywhere($argv)
            || ProjectRootResolver::isProjectRoot($projectRoot)
            || is_dir(PhelProjectDirectory::path($projectRoot))
        ) {
            return null;
        }

        $base = self::baseDirectory();
        if ($base === null) {
            return null;
        }

        $dir = $base . '/' . hash('xxh128', $projectRoot);
        if (is_dir($dir)) {
            // Its age tells removeUnused() when it was last used.
            @touch($dir);

            return $dir;
        }

        self::removeUnused($base);

        return @mkdir($dir, 0o700) || is_dir($dir) ? $dir : null;
    }

    /**
     * @param list<string> $argv
     */
    private static function runsAnywhere(array $argv): bool
    {
        foreach (array_slice($argv, 1) as $argument) {
            if (!str_starts_with($argument, '-')) {
                return in_array($argument, self::COMMANDS, true) || ScriptPath::matches($argument);
            }
        }

        return false;
    }

    /**
     * Null unless it belongs to this user, since Phel runs the PHP it keeps
     * there. Under `sudo` with the caller's HOME it does not, and in a HOME
     * that many share, such as `/tmp`, somebody else can create it first.
     */
    private static function baseDirectory(): ?string
    {
        $cacheHome = self::cacheHome();
        if ($cacheHome === null) {
            return null;
        }

        $base = $cacheHome . '/' . self::DIRECTORY_NAME;
        $existing = $base;
        while (!is_dir($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }

        if (CurrentUser::hasPosixOwners() && @fileowner($existing) !== CurrentUser::id()) {
            return null;
        }

        if (!is_dir($base) && !@mkdir($base, 0o700, true) && !is_dir($base)) {
            return null;
        }

        return is_writable($base) ? $base : null;
    }

    private static function removeUnused(string $base): void
    {
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^[0-9a-f]{32}$/', basename($dir)) === 1
                && (int) @filemtime($dir) < time() - self::UNUSED_AFTER_SECONDS
            ) {
                new OpcacheFileCachePruner(new OpcacheFileCache($dir))->clearContents();
                @rmdir($dir);
            }
        }
    }

    private static function cacheHome(): ?string
    {
        $configured = self::absolutePath('XDG_CACHE_HOME');
        if ($configured !== null) {
            return $configured;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return self::absolutePath('LOCALAPPDATA');
        }

        $home = self::absolutePath('HOME');
        if ($home === null) {
            return null;
        }

        return $home . (PHP_OS_FAMILY === 'Darwin' ? '/Library/Caches' : '/.cache');
    }

    private static function absolutePath(string $variable): ?string
    {
        $value = getenv($variable);

        return is_string($value) && PhelProjectDirectory::isAbsolutePath($value) ? rtrim($value, '/\\') : null;
    }
}

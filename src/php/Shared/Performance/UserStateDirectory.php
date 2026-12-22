<?php

declare(strict_types=1);

namespace Phel\Shared\Performance;

use Phel\Shared\CurrentUser;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\ProjectRootResolver;

use function array_find;
use function array_slice;
use function basename;
use function dirname;
use function filemtime;
use function fileowner;
use function fileperms;
use function getenv;
use function glob;
use function hash;
use function in_array;
use function is_dir;
use function is_link;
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
 * Where `phel eval`, `phel doc` and a script started by its path keep their
 * state outside a project. They work in any directory, where a `.phel/` would
 * be litter.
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

    private const array COMMANDS = ['eval', 'e', 'doc'];

    private const string CLEAR_COMMAND = 'cache:clear';

    private const int UNUSED_AFTER_SECONDS = 30 * 86_400;

    /**
     * @param list<string> $argv the `phel` script first
     *
     * @return string|null null when the state belongs in `<projectRoot>/.phel`
     */
    public static function forInvocation(array $argv, string $projectRoot): ?string
    {
        $command = self::command($argv);
        if (PhelProjectDirectory::dirOverride() !== null
            || !in_array($command, [...self::COMMANDS, self::CLEAR_COMMAND], true) && !ScriptPath::matches($command)
            || ProjectRootResolver::isProjectRoot($projectRoot)
            || is_dir(PhelProjectDirectory::path($projectRoot))
        ) {
            return null;
        }

        $base = self::baseDirectory(create: $command !== self::CLEAR_COMMAND);
        if ($base === null) {
            return null;
        }

        $dir = $base . '/' . hash('xxh128', $projectRoot);
        if (is_dir($dir)) {
            // Its age tells removeUnused() when it was last used.
            @touch($dir);

            return $dir;
        }

        if ($command === self::CLEAR_COMMAND) {
            return null;
        }

        self::removeUnused($base);

        return @mkdir($dir, 0o700) || is_dir($dir) ? $dir : null;
    }

    /**
     * @param list<string> $argv
     */
    private static function command(array $argv): string
    {
        return array_find(array_slice($argv, 1), static fn(string $argument): bool => !str_starts_with($argument, '-')) ?? '';
    }

    /**
     * Null unless it belongs to this user and nobody else can write to it,
     * since Phel runs the PHP it keeps there. Under `sudo` with the caller's
     * HOME it does not, and in a HOME that many share, such as `/tmp`,
     * somebody else can create it first.
     */
    private static function baseDirectory(bool $create): ?string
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

        if (!is_dir($base) && (!$create || (!@mkdir($base, 0o700, true) && !is_dir($base)))) {
            return null;
        }

        $isOpenToOthers = CurrentUser::hasPosixOwners() && ((int) @fileperms($base) & 0o022) !== 0;

        return is_writable($base) && !$isOpenToOthers ? $base : null;
    }

    private static function removeUnused(string $base): void
    {
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^[0-9a-f]{32}$/', basename($dir)) === 1
                && !is_link($dir)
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

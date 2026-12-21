<?php

declare(strict_types=1);

namespace Phel\Shared\Performance;

use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\ProjectRootResolver;

use function array_slice;
use function getenv;
use function in_array;
use function is_dir;
use function is_string;
use function is_writable;
use function mkdir;
use function rtrim;
use function str_starts_with;

use const PHP_OS_FAMILY;

/**
 * Where `phel eval` and a script started by its path keep their state outside
 * a project. Both work in any directory, where a `.phel/` would be litter and
 * the cache would start cold every time.
 *
 * @internal
 */
final class UserStateDirectory
{
    private const string DIRECTORY_NAME = 'phel';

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

        $cacheHome = self::cacheHome();
        if ($cacheHome === null) {
            return null;
        }

        // 0700: Phel runs the PHP it keeps there.
        $dir = $cacheHome . '/' . self::DIRECTORY_NAME;
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            return null;
        }

        return is_writable($dir) ? $dir : null;
    }

    /**
     * @param list<string> $argv
     */
    private static function runsAnywhere(array $argv): bool
    {
        foreach (array_slice($argv, 1) as $argument) {
            if (!str_starts_with($argument, '-')) {
                return in_array($argument, ['eval', 'e'], true) || ScriptPath::matches($argument);
            }
        }

        return false;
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

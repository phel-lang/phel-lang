<?php

declare(strict_types=1);

namespace Phel\Shared\Process;

use function array_last;
use function array_pop;
use function explode;
use function fclose;
use function function_exists;
use function getenv;
use function is_executable;
use function is_file;
use function is_resource;
use function proc_close;
use function proc_open;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function stream_get_contents;
use function strtolower;
use function trim;

/**
 * @internal
 *
 * Runs a program without a shell, so no POSIX-only syntax (`2>/dev/null`,
 * `cd dir &&`, `command -v`) reaches `cmd.exe` on Windows.
 */
final class ExternalProgram
{
    /**
     * Runs `$command` (program first) from an argument list, with stdin
     * empty and stderr discarded.
     *
     * @param non-empty-list<string> $command
     *
     * @return array{0: int, 1: list<string>}|null exit status and stdout lines, or null when the program cannot start
     */
    public static function run(array $command): ?array
    {
        $command = self::resolve($command);
        if ($command === null || !function_exists('proc_open')) {
            return null;
        }

        $pipes = [];
        $process = @proc_open($command, [0 => ['null'], 1 => ['pipe', 'w'], 2 => ['null']], $pipes);
        if (!is_resource($process)) {
            return null;
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);

        return [$status, self::lines($stdout)];
    }

    /**
     * The command to hand to `proc_open`. On Windows the program becomes the
     * absolute path found on `PATH`, because Windows would otherwise run a
     * program of that name from the current directory first. Null when it is
     * not found there.
     *
     * @param non-empty-list<string> $command
     *
     * @return non-empty-list<string>|null
     */
    public static function resolve(array $command): ?array
    {
        if (!self::isWindows()) {
            return $command;
        }

        $program = self::find($command[0]);
        if ($program === null) {
            return null;
        }

        $command[0] = $program;

        return $command;
    }

    public static function isOnPath(string $binary): bool
    {
        return self::find($binary) !== null;
    }

    /**
     * The executable file `$binary` names: itself when it holds a directory
     * separator, else the first match in a `PATH` directory. On Windows each
     * `PATHEXT` suffix is tried too.
     */
    public static function find(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        if (str_contains($binary, '/') || str_contains($binary, DIRECTORY_SEPARATOR)) {
            return self::isExecutableFile($binary) ? $binary : null;
        }

        $path = getenv('PATH');
        if ($path === false || $path === '') {
            return null;
        }

        $suffixes = ['', ...self::pathExtSuffixes()];
        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $dir = trim($dir, '"');
            if ($dir === '') {
                if (self::isWindows()) {
                    continue;
                }

                $dir = '.';
            }

            foreach ($suffixes as $suffix) {
                $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $binary . $suffix;
                if (self::isExecutableFile($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    /**
     * On Windows `is_executable()` accepts only real binaries (`.exe`,
     * `.com`), so a `.bat` or `.cmd` file counts by its `PATHEXT` suffix.
     */
    private static function isExecutableFile(string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }

        foreach (self::pathExtSuffixes() as $suffix) {
            if (str_ends_with(strtolower($file), $suffix)) {
                return true;
            }
        }

        return is_executable($file);
    }

    /**
     * @return list<string> lower-case suffixes, empty outside Windows
     */
    private static function pathExtSuffixes(): array
    {
        if (!self::isWindows()) {
            return [];
        }

        $pathExt = getenv('PATHEXT');
        $suffixes = [];
        foreach (explode(';', $pathExt === false || $pathExt === '' ? '.COM;.EXE;.BAT;.CMD' : $pathExt) as $suffix) {
            if ($suffix !== '') {
                $suffixes[] = strtolower($suffix);
            }
        }

        return $suffixes;
    }

    private static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /**
     * Splits like `exec()`: no entry for the final newline, trailing
     * whitespace dropped from each line.
     *
     * @return list<string>
     */
    private static function lines(string $stdout): array
    {
        if ($stdout === '') {
            return [];
        }

        $lines = explode("\n", $stdout);
        if (array_last($lines) === '') {
            array_pop($lines);
        }

        $trimmed = [];
        foreach ($lines as $line) {
            $trimmed[] = rtrim($line);
        }

        return $trimmed;
    }
}

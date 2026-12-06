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
     * Runs `$command` (program first) from an argument list, with stderr
     * discarded.
     *
     * @param non-empty-list<string> $command
     *
     * @return array{0: int, 1: list<string>}|null exit status and stdout lines, or null when the program cannot start
     */
    public static function run(array $command, ?string $cwd = null): ?array
    {
        if (!function_exists('proc_open')) {
            return null;
        }

        $pipes = [];
        $process = @proc_open(
            $command,
            [0 => ['file', self::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::nullDevice(), 'w']],
            $pipes,
            $cwd,
        );
        if (!is_resource($process)) {
            return null;
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);

        return [$status, self::lines($stdout)];
    }

    /**
     * Whether `$binary` names an executable file, directly when it holds a
     * directory separator, else in a `PATH` directory. On Windows each
     * `PATHEXT` suffix is tried too.
     */
    public static function isOnPath(string $binary): bool
    {
        if ($binary === '') {
            return false;
        }

        if (str_contains($binary, '/') || str_contains($binary, DIRECTORY_SEPARATOR)) {
            return self::isExecutableFile($binary);
        }

        $path = getenv('PATH');
        if ($path === false || $path === '') {
            return false;
        }

        $suffixes = ['', ...self::pathExtSuffixes()];
        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $dir = trim($dir, '"');
            $dir = $dir === '' ? '.' : rtrim($dir, '/\\');
            foreach ($suffixes as $suffix) {
                if (self::isExecutableFile($dir . DIRECTORY_SEPARATOR . $binary . $suffix)) {
                    return true;
                }
            }
        }

        return false;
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

    private static function nullDevice(): string
    {
        return self::isWindows() ? 'NUL' : '/dev/null';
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

<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Phel\Shared\PathContainment;

use function dirname;
use function getcwd;
use function preg_replace_callback;
use function rtrim;
use function str_starts_with;

/**
 * Catalog prose names files as `docs/...`, relative to the Phel checkout. In a
 * user project those files live under `vendor/phel-lang/phel-lang/docs/`, so
 * text printed to the user names them from where the command runs.
 *
 * @internal
 */
final class InstallDocsPath
{
    public static function rewrite(
        string $text,
        ?string $workingDir = null,
        ?string $installDir = null,
        PathContainment $paths = new PathContainment(),
    ): string {
        $prefix = self::prefix(
            $workingDir ?? (string) getcwd(),
            $installDir ?? dirname(__DIR__, 5),
            $paths,
        );

        if ($prefix === '') {
            return $text;
        }

        return (string) preg_replace_callback('~(?<![\w/.-])docs/~', static fn(): string => $prefix . 'docs/', $text);
    }

    private static function prefix(string $workingDir, string $installDir, PathContainment $paths): string
    {
        // The PHAR ships no docs, so there is no better path to print.
        if (str_starts_with($installDir, 'phar://')) {
            return '';
        }

        $relative = $paths->relativeTo($installDir, $workingDir);
        if ($relative === null) {
            return rtrim($installDir, '/') . '/';
        }

        return $relative === '' ? '' : rtrim($relative, '/') . '/';
    }
}

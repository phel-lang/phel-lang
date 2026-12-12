<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Run\Domain\Test\JunitOutputException;

use function dirname;
use function strlen;

/**
 * @internal
 */
final class JunitOutput
{
    public static function checkDestination(string $path): void
    {
        $localPath = preg_replace('~^file://(?:localhost)?(?=/)~i', '', $path) ?? $path;
        if (str_contains($localPath, '://')) {
            return;
        }

        if (DIRECTORY_SEPARATOR === '\\' && preg_match('~^/[a-z]:/~i', $localPath)) {
            $localPath = substr($localPath, 1);
        }

        $parent = dirname($localPath);
        if (!is_dir($parent) || is_dir($path) || !is_writable(file_exists($path) ? $path : $parent)) {
            throw new JunitOutputException($path);
        }
    }

    public static function write(string $path, string $xml): void
    {
        if (@file_put_contents($path, $xml) !== strlen($xml)) {
            throw new JunitOutputException($path);
        }
    }
}

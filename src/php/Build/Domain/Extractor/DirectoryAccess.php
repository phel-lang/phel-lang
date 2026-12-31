<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Extractor;

use function clearstatcache;
use function is_dir;
use function is_executable;
use function is_readable;

/**
 * @internal
 */
final class DirectoryAccess
{
    /**
     * Whether the directory is there but its files cannot be read. Without the
     * execute permission they can be listed but not opened.
     */
    public static function isLocked(string $directory): bool
    {
        if (is_readable($directory) && (DIRECTORY_SEPARATOR === '\\' || is_executable($directory))) {
            return false;
        }

        clearstatcache(true, $directory);

        return is_dir($directory);
    }
}

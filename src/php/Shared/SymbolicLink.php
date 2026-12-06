<?php

declare(strict_types=1);

namespace Phel\Shared;

use function is_link;
use function rmdir;
use function unlink;

use const PHP_OS_FAMILY;

/**
 * @internal
 */
final class SymbolicLink
{
    /**
     * Removes the link itself, never its target. A path that is not a link is
     * left alone and reported as not removed.
     */
    public static function remove(string $path): bool
    {
        if (!is_link($path)) {
            return false;
        }

        if (@unlink($path)) {
            return true;
        }

        // Windows removes a link to a directory with rmdir() only.
        return PHP_OS_FAMILY === 'Windows' && @rmdir($path);
    }
}

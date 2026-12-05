<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Process;

use function filemtime;
use function fileowner;
use function function_exists;
use function glob;
use function is_file;
use function posix_geteuid;
use function sys_get_temp_dir;
use function time;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * A server killed with SIGKILL cannot remove the request, result, JUnit and
 * output capture files of the call it was running. The next server removes
 * those of this user older than the longest deadline, so a running server's
 * are safe.
 *
 * @internal
 */
final class StaleTempFiles
{
    private const array PREFIXES = ['phel-mcp-request-', 'phel-mcp-result-', 'phel-mcp-junit-', 'phel-mcp-out-', 'phel-mcp-err-'];

    /**
     * @return int how many files were removed
     */
    public static function remove(int $olderThanSeconds, ?string $directory = null): int
    {
        $directory ??= sys_get_temp_dir();
        $cutoff = time() - $olderThanSeconds;
        $user = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $removed = 0;
        foreach (self::PREFIXES as $prefix) {
            foreach (glob($directory . DIRECTORY_SEPARATOR . $prefix . '*') ?: [] as $file) {
                if (!is_file($file) || (int) @filemtime($file) >= $cutoff) {
                    continue;
                }

                if ($user !== null && @fileowner($file) !== $user) {
                    continue;
                }

                if (@unlink($file)) {
                    ++$removed;
                }
            }
        }

        return $removed;
    }
}

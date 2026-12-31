<?php

declare(strict_types=1);

namespace Phel\Run\Application\Agent;

use Phel\Shared\SymbolicLink;
use RuntimeException;

use function dirname;
use function file_exists;
use function file_get_contents;
use function hash;
use function is_dir;
use function is_link;
use function scandir;
use function sprintf;
use function str_replace;

/**
 * Every filesystem write `agent-install` performs, with its return value
 * checked. An unchecked `copy()` failure reads to the user as a successful
 * install, which is the worst outcome for a command whose whole job is putting
 * files where someone expects to find them.
 *
 * @internal
 */
final class AgentFileOperations
{
    public const string BACKUP_SUFFIX = '.pre-phel.bak';

    /** Change detection only, never a security boundary. */
    private const string HASH_ALGO = 'xxh128';

    /**
     * Null for a file that cannot be read, and for a link: no install leaves
     * one, so what it points to is not ours. Git can check a file out with other
     * line endings, which is no change.
     */
    public static function hash(string $path): ?string
    {
        $contents = is_link($path) ? false : @file_get_contents($path);

        return $contents === false ? null : hash(self::HASH_ALGO, str_replace("\r\n", "\n", $contents));
    }

    /**
     * The first free name for a backup beside the file, so a second one never
     * replaces the first.
     */
    public static function freeBackupName(string $path): string
    {
        $name = $path . self::BACKUP_SUFFIX;
        for ($n = 1; file_exists($name) || is_link($name); ++$n) {
            $name = $path . self::BACKUP_SUFFIX . '.' . $n;
        }

        return $name;
    }

    public static function copy(string $source, string $target): void
    {
        self::deleteLink($target);
        if (!copy($source, $target)) {
            throw new RuntimeException(sprintf('Cannot copy %s to %s', $source, $target));
        }
    }

    public static function write(string $path, string $contents): void
    {
        self::deleteLink($path);
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException(sprintf('Cannot write file: %s', $path));
        }
    }

    /**
     * Writes a file the user owns so that a crash leaves the old bytes or the
     * new ones, never half of each: a temp file in the same directory, then
     * rename(). A symlink is followed, so the link stays a link, and an
     * existing file keeps its permissions.
     */
    public static function replace(string $path, string $contents): void
    {
        if (is_link($path)) {
            $target = realpath($path);
            if ($target === false) {
                throw new RuntimeException(sprintf('Cannot write through a dangling symlink: %s', $path));
            }

            $path = $target;
        }

        // tempnam() creates the file 0600, so a private config is never
        // readable by others while it is written.
        $temp = @tempnam(dirname($path), '.' . basename($path) . '.');
        if ($temp === false || realpath(dirname($temp)) !== realpath(dirname($path))) {
            if ($temp !== false) {
                @unlink($temp);
            }

            throw new RuntimeException(sprintf('Cannot write file: %s', $path));
        }

        $permissions = is_file($path) ? fileperms($path) : false;
        if (file_put_contents($temp, $contents) === false
            || !chmod($temp, $permissions === false ? 0o666 & ~umask() : $permissions & 0o7777)
            || !rename($temp, $path)) {
            @unlink($temp);

            throw new RuntimeException(sprintf('Cannot write file: %s', $path));
        }
    }

    public static function rename(string $from, string $to): void
    {
        if (!rename($from, $to)) {
            throw new RuntimeException(sprintf('Cannot move %s to %s', $from, $to));
        }
    }

    public static function delete(string $path): void
    {
        if (!unlink($path)) {
            throw new RuntimeException(sprintf('Cannot delete file: %s', $path));
        }
    }

    /**
     * Returns whether the directory is gone. A link to an empty one stays:
     * rmdir() refuses it, and the directory behind it is not ours.
     */
    public static function deleteEmptyDirectory(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir) || scandir($dir) !== ['.', '..']) {
            return false;
        }

        if (!rmdir($dir)) {
            throw new RuntimeException(sprintf('Cannot delete directory: %s', $dir));
        }

        return true;
    }

    public static function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!@mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Cannot create directory: %s', $dir));
        }
    }

    /**
     * A link can come with the repository and point to any file, which a write
     * would change.
     */
    private static function deleteLink(string $path): void
    {
        if (is_link($path) && !SymbolicLink::remove($path)) {
            throw new RuntimeException(sprintf('Cannot delete link: %s', $path));
        }
    }
}

<?php

declare(strict_types=1);

namespace Phel\Run\Application\SelfUpdate;

use Phel\Run\Domain\SelfUpdate\Release;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceInterface;
use Phel\Run\Domain\SelfUpdate\SelfUpdateException;
use Throwable;

use function basename;
use function bin2hex;
use function chgrp;
use function chmod;
use function chown;
use function copy;
use function dirname;
use function fclose;
use function fflush;
use function filegroup;
use function fileowner;
use function fileperms;
use function flock;
use function fopen;
use function fsync;
use function fwrite;
use function getenv;
use function hash;
use function is_file;
use function is_resource;
use function preg_match;
use function preg_quote;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rename;
use function rewind;
use function scandir;
use function sprintf;
use function stream_get_contents;
use function strlen;
use function strtok;
use function tmpfile;
use function trim;
use function umask;
use function unlink;

use const LOCK_EX;
use const LOCK_NB;
use const PHP_OS_FAMILY;

/**
 * Prepares to replace a `phel.phar` with a release. Every new file is written
 * under another name in the same directory, checked, and renamed into place,
 * so at every moment the PHAR and the earlier file are complete or absent. The
 * last rename is left to the caller: see {@see PharReplacement}.
 *
 * @internal
 */
final readonly class PharUpdater
{
    private const string BACKUP_SUFFIX = '.old';

    private const string NEW_FILE_SUFFIX = '.new-';

    /**
     * @param resource|null $lock
     */
    private function __construct(
        private ReleaseSourceInterface $source,
        private string $pharPath,
        private string $phpBinary,
        private mixed $lock,
    ) {}

    /**
     * Two updates at once would each save the other's file as the earlier one.
     * So the lock comes first, before anything that takes time.
     *
     * @throws SelfUpdateException when another update runs
     */
    public static function lock(ReleaseSourceInterface $source, string $pharPath, string $phpBinary): self
    {
        return new self($source, $pharPath, $phpBinary, self::lockFile($pharPath));
    }

    /**
     * @param string $current version of the running PHAR, kept for a rollback
     *
     * @throws SelfUpdateException when the release cannot be installed; the PHAR is as it was then
     */
    public function prepare(Release $release, string $current): PharReplacement
    {
        $this->removeLeftovers();
        $newFile = $this->createFile();
        try {
            $this->download($release, $newFile);
            $this->assertStarts($release, $newFile);
            $this->backUp($current);
        } catch (Throwable $throwable) {
            @unlink($newFile);

            throw $throwable;
        }

        return new PharReplacement($release->version, $newFile, $this->pharPath, $this->lock);
    }

    /**
     * @throws SelfUpdateException when there is no earlier file that works
     */
    public function prepareRollback(): PharReplacement
    {
        $backup = $this->backupPath();
        if (!is_file($backup)) {
            throw new SelfUpdateException(sprintf('There is no earlier version to go back to: %s does not exist.', $backup));
        }

        [$version, $output] = $this->start($backup);
        if ($version === null) {
            throw new SelfUpdateException(sprintf('The earlier version in %s does not start, so nothing was changed. %s', $backup, $this->firstLine($output)));
        }

        return new PharReplacement($version, $backup, $this->pharPath, $this->lock);
    }

    /**
     * @return resource|null null where another update cannot be seen: on a file
     *                       system without locks, and on Windows, where a lock
     *                       would keep PHP from reading the archive it runs from
     */
    private static function lockFile(string $pharPath): mixed
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return null;
        }

        $phar = @fopen($pharPath, 'r');
        if ($phar === false || flock($phar, LOCK_EX | LOCK_NB, $isLocked)) {
            return $phar ?: null;
        }

        if ($isLocked === 1) {
            throw new SelfUpdateException(sprintf('Another self-update of %s is running.', $pharPath));
        }

        return null;
    }

    /**
     * What a run that was stopped halfway has left. Without a lock it could
     * belong to one that still runs.
     */
    private function removeLeftovers(): void
    {
        if ($this->lock === null) {
            return;
        }

        $dir = dirname($this->pharPath);
        $pattern = '/^' . preg_quote(basename($this->pharPath) . self::NEW_FILE_SUFFIX, '/') . '[0-9a-f]{16}$/';
        foreach (@scandir($dir) ?: [] as $name) {
            if (preg_match($pattern, $name) === 1) {
                @unlink($dir . '/' . $name);
            }
        }
    }

    /**
     * Not `tempnam()`: it chooses the length of the name, so what it leaves
     * could not be told from a file of the user. Like there, nobody else can
     * open the file: who has it open can write to it after the update.
     */
    private function createFile(): string
    {
        $path = $this->pharPath . self::NEW_FILE_SUFFIX . bin2hex(random_bytes(8));
        $umask = umask(0o077);
        $file = @fopen($path, 'x');
        umask($umask);
        if ($file === false) {
            throw new SelfUpdateException(sprintf('Cannot write to %s. Run the command as a user who can.', dirname($path)));
        }

        fclose($file);

        return $path;
    }

    private function download(Release $release, string $path): void
    {
        $archive = $this->source->download($release);
        if (hash('sha256', $archive) !== $release->sha256) {
            throw new SelfUpdateException(sprintf(
                'The download of Phel %s does not match the sha256 GitHub publishes for it. Nothing was changed.',
                $release->version,
            ));
        }

        if (!$this->write($path, $archive) || !$this->takeOverAttributes($path)) {
            throw new SelfUpdateException('Cannot write ' . $path);
        }
    }

    /**
     * Down to the disk: after a power cut the renamed file must not be empty.
     */
    private function write(string $path, string $contents): bool
    {
        $file = @fopen($path, 'w');
        if ($file === false) {
            return false;
        }

        try {
            return @fwrite($file, $contents) === strlen($contents) && @fflush($file) && @fsync($file);
        } finally {
            fclose($file);
        }
    }

    /**
     * A release can need a newer PHP or another extension than this one has.
     */
    private function assertStarts(Release $release, string $path): void
    {
        [$version, $output] = $this->start($path);
        if ($version === $release->version) {
            return;
        }

        throw new SelfUpdateException(sprintf(
            'Phel %s does not start here, so nothing was changed. %s',
            $release->version,
            $this->firstLine($output),
        ));
    }

    /**
     * @return array{string|null, string} the version it reports, null when it
     *                                    fails, and stdout with stderr
     */
    private function start(string $path): array
    {
        $log = tmpfile();
        if ($log === false) {
            return [null, 'PHP cannot create a temporary file.'];
        }

        // Forced colours would put codes around the version, and `-q` hides it:
        // the console hands both on to what it starts.
        $process = @proc_open(
            [$this->phpBinary, $path, '--version', '--no-ansi'],
            [0 => ['null'], 1 => $log, 2 => $log],
            $pipes,
            env_vars: ['SHELL_VERBOSITY' => '0'] + getenv(),
        );
        if (!is_resource($process)) {
            return [null, 'PHP cannot start a process to try it.'];
        }

        $exitCode = proc_close($process);
        rewind($log);
        $output = (string) stream_get_contents($log);
        if ($exitCode !== 0 || preg_match('/^Phel (v\d\S*)\s*$/m', $output, $version) !== 1) {
            return [null, $output];
        }

        return [$version[1], $output];
    }

    private function firstLine(string $output): string
    {
        return (string) strtok(trim($output), "\n");
    }

    private function backUp(string $current): void
    {
        $copy = $this->createFile();
        try {
            if (!@copy($this->pharPath, $copy) || !$this->takeOverAttributes($copy)) {
                throw new SelfUpdateException('Cannot write ' . $copy);
            }

            // Another update can have finished just before this one got the lock.
            if ($this->start($copy)[0] !== $current) {
                throw new SelfUpdateException(sprintf('%s is not Phel %s any more, so nothing was changed. Run the command again.', $this->pharPath, $current));
            }

            if (!@rename($copy, $this->backupPath())) {
                throw new SelfUpdateException('Cannot write ' . $this->backupPath());
            }
        } catch (Throwable $throwable) {
            @unlink($copy);

            throw $throwable;
        }
    }

    private function takeOverAttributes(string $path): bool
    {
        // Only root can give a file away. For everybody else it is theirs already.
        @chown($path, (int) fileowner($this->pharPath));
        @chgrp($path, (int) filegroup($this->pharPath));

        return @chmod($path, ((int) fileperms($this->pharPath)) & 0o777);
    }

    private function backupPath(): string
    {
        return $this->pharPath . self::BACKUP_SUFFIX;
    }
}

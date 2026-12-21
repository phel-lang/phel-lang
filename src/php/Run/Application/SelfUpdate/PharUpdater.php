<?php

declare(strict_types=1);

namespace Phel\Run\Application\SelfUpdate;

use Closure;
use Phel\Run\Domain\SelfUpdate\Release;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceInterface;
use Phel\Run\Domain\SelfUpdate\SelfUpdateException;
use Throwable;

use function chmod;
use function copy;
use function dirname;
use function file_put_contents;
use function fileperms;
use function hash;
use function is_file;
use function is_resource;
use function preg_match;
use function proc_close;
use function proc_open;
use function realpath;
use function rename;
use function rewind;
use function sprintf;
use function str_contains;
use function stream_get_contents;
use function strlen;
use function strtok;
use function tempnam;
use function tmpfile;
use function trim;
use function unlink;

/**
 * Replaces a `phel.phar` with a release. The new file is written next to the
 * old one, checked, started once, and renamed over it, so at every moment the
 * path holds one complete archive. The old file stays as `<path>.old`.
 *
 * The rename is left to the caller, as a closure that loads no class: once the
 * running archive is replaced, PHP reads the next class of this process from
 * the new file with the offsets of the old one, and fails.
 *
 * @internal
 */
final readonly class PharUpdater
{
    private const string BACKUP_SUFFIX = '.old';

    public function __construct(
        private ReleaseSourceInterface $source,
        private string $pharPath,
        private string $phpBinary,
    ) {}

    /**
     * @throws SelfUpdateException when the release cannot be installed; nothing changed then
     *
     * @return Closure(): bool puts the release in place; false when it could not
     */
    public function prepare(Release $release): Closure
    {
        $temp = $this->reserveFileNextToThePhar();
        try {
            $this->download($release, $temp);
            $this->assertStarts($release, $temp);
            $this->copyWithPermissions($this->pharPath, $this->backupPath());
        } catch (Throwable $throwable) {
            @unlink($temp);

            throw $throwable;
        }

        return $this->replaceWith($temp);
    }

    /**
     * @throws SelfUpdateException when there is no earlier file
     *
     * @return array{string, Closure(): bool} the version of the earlier file, and what puts it back
     */
    public function prepareRollback(): array
    {
        $backup = $this->backupPath();
        if (!is_file($backup)) {
            throw new SelfUpdateException(sprintf('There is no earlier version to go back to: %s does not exist.', $backup));
        }

        $version = preg_match('/\bv\d\S*/', $this->start($backup)[1], $match) === 1 ? $match[0] : 'the earlier version';

        return [$version, $this->replaceWith($backup)];
    }

    /**
     * @return Closure(): bool
     */
    private function replaceWith(string $file): Closure
    {
        $pharPath = $this->pharPath;

        return static fn(): bool => @rename($file, $pharPath);
    }

    private function reserveFileNextToThePhar(): string
    {
        $dir = dirname($this->pharPath);
        // In a directory it cannot write to, tempnam() falls back to the system one.
        $temp = @tempnam($dir, 'phel-');
        if ($temp !== false && realpath(dirname($temp)) === realpath($dir)) {
            return $temp;
        }

        if ($temp !== false) {
            @unlink($temp);
        }

        throw new SelfUpdateException(sprintf('Cannot write to %s. Run the command as a user who can.', $dir));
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

        if (@file_put_contents($path, $archive) !== strlen($archive) || !@chmod($path, $this->permissions())) {
            throw new SelfUpdateException('Cannot write ' . $path);
        }
    }

    /**
     * A release can need a newer PHP or another extension than this one has.
     */
    private function assertStarts(Release $release, string $path): void
    {
        [$exitCode, $output] = $this->start($path);
        if ($exitCode === 0 && str_contains($output, $release->version)) {
            return;
        }

        throw new SelfUpdateException(sprintf(
            'Phel %s does not start here, so nothing was changed. %s',
            $release->version,
            (string) strtok(trim($output), "\n"),
        ));
    }

    /**
     * @return array{int, string} exit code, and stdout with stderr
     */
    private function start(string $path): array
    {
        $log = tmpfile();
        if ($log === false) {
            return [1, 'PHP cannot create a temporary file.'];
        }

        $process = @proc_open([$this->phpBinary, $path, '--version'], [0 => ['null'], 1 => $log, 2 => $log], $pipes);
        if (!is_resource($process)) {
            return [1, 'PHP cannot start a process to try it.'];
        }

        $exitCode = proc_close($process);
        rewind($log);

        return [$exitCode, (string) stream_get_contents($log)];
    }

    private function copyWithPermissions(string $from, string $to): void
    {
        if (!@copy($from, $to) || !@chmod($to, $this->permissions())) {
            throw new SelfUpdateException('Cannot write ' . $to);
        }
    }

    private function permissions(): int
    {
        return ((int) fileperms($this->pharPath)) & 0o777;
    }

    private function backupPath(): string
    {
        return $this->pharPath . self::BACKUP_SUFFIX;
    }
}

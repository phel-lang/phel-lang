<?php

declare(strict_types=1);

namespace Phel\Mcp\Application;

use FilesystemIterator;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\CommandFacadeInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

use function array_filter;
use function array_intersect_key;
use function array_unique;
use function array_values;
use function hash_file;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_dir;
use function str_ends_with;
use function time;

/**
 * The project index `resolve`, `references` and `complete` read. It is a
 * cache, not a session: built from the configured source and test
 * directories on first use, and rebuilt when a `.phel` file under them is
 * added, removed or changed, so an agent that edits a file sees the edit.
 *
 * @internal
 */
final class ProjectIndexCache
{
    private const int RECENT_SECONDS = 2;

    private ?ProjectIndex $index = null;

    private string $fingerprint = '';

    /** @var array<string, array{int, int, string}> path => mtime, size, content hash */
    private array $fileHashes = [];

    public function __construct(
        private readonly ApiFacadeInterface $apiFacade,
        private readonly CommandFacadeInterface $commandFacade,
    ) {}

    public function get(): ProjectIndex
    {
        $directories = $this->directories();
        $fingerprint = $this->fingerprint($directories);
        if (!$this->index instanceof ProjectIndex || $fingerprint !== $this->fingerprint) {
            $this->index = $directories === [] ? new ProjectIndex([], []) : $this->apiFacade->indexProject($directories);
            $this->fingerprint = $fingerprint;
        }

        return $this->index;
    }

    /**
     * @return list<string>
     */
    private function directories(): array
    {
        return array_values(array_filter(
            array_unique([...$this->commandFacade->getSourceDirectories(), ...$this->commandFacade->getTestDirectories()]),
            is_dir(...),
        ));
    }

    /**
     * @param list<string> $directories
     */
    private function fingerprint(array $directories): string
    {
        $hash = hash_init('xxh128');
        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($directories as $directory) {
            hash_update($hash, $directory . "\0");
            try {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                );
                /** @var SplFileInfo $file */
                foreach ($files as $file) {
                    if (str_ends_with($file->getFilename(), '.phel')) {
                        $path = $file->getPathname();
                        $seen[$path] = true;
                        hash_update($hash, $path . ':' . $this->contentHash($path, $file->getMTime(), $file->getSize()) . "\0");
                    }
                }
            } catch (UnexpectedValueException) {
                // An unreadable directory: index what can be read.
            }
        }

        $this->fileHashes = array_intersect_key($this->fileHashes, $seen);

        return hash_final($hash);
    }

    /**
     * The content decides, since a same-size edit within one second keeps the
     * stat. Only a file whose stat changed, or whose mtime is too recent to
     * rule out such an edit, is read again.
     */
    private function contentHash(string $path, int $mtime, int $size): string
    {
        $known = $this->fileHashes[$path] ?? null;
        if ($known !== null && $known[0] === $mtime && $known[1] === $size && $mtime < time() - self::RECENT_SECONDS) {
            return $known[2];
        }

        $contentHash = @hash_file('xxh128', $path) ?: '';
        $this->fileHashes[$path] = [$mtime, $size, $contentHash];

        return $contentHash;
    }
}

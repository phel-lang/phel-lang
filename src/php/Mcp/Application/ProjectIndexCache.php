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
use function array_unique;
use function array_values;
use function hash_file;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_dir;
use function str_ends_with;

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
    private ?ProjectIndex $index = null;

    private string $fingerprint = '';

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
        foreach ($directories as $directory) {
            hash_update($hash, $directory . "\0");
            try {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                );
                /** @var SplFileInfo $file */
                foreach ($files as $file) {
                    if (str_ends_with($file->getFilename(), '.phel')) {
                        // Content, not mtime: a same-size edit within one second must rebuild.
                        hash_update($hash, $file->getPathname() . ':' . (string) @hash_file('xxh128', $file->getPathname()) . "\0");
                    }
                }
            } catch (UnexpectedValueException) {
                // An unreadable directory: index what can be read.
            }
        }

        return hash_final($hash);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Run\Application\Agent;

use FilesystemIterator;
use Phel\Run\Domain\Agent\AgentDocsManifest;
use Phel\Run\Domain\Agent\AgentDocsRemoval;
use Phel\Run\Domain\Agent\AgentDocsSyncResult;
use Phel\Shared\PathContainment;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_intersect;
use function dirname;
use function explode;
use function file_exists;
use function in_array;
use function is_file;
use function is_link;
use function ksort;
use function realpath;
use function sort;
use function sprintf;
use function str_replace;
use function strlen;
use function substr;

/**
 * Incremental `.agents/` sync.
 *
 * The old copy was all-or-nothing: the whole tree was skipped when it existed,
 * and `--force` then rewrote every file. This walks the bundled tree file by
 * file and classifies each one against the install manifest, so a re-run picks
 * up new and updated docs while leaving anything the user edited exactly where
 * it is.
 *
 * @internal
 */
final readonly class AgentDocsSynchronizer
{
    private const string EXAMPLES_SUBDIR = 'examples';

    /**
     * The agnostic-ai pack is applied from `vendor/` by agnostic-ai itself;
     * a copy under `.agents/` would only be a second, stale source.
     */
    private const string PACK_SUBDIR = 'agent-pack';

    /** What running a sample app leaves beside its sources. */
    private const array LOCAL_DIRECTORIES = ['vendor', '.phel', 'out', 'var', 'cache'];

    public function __construct(
        private AgentManifestStore $manifestStore = new AgentManifestStore(),
    ) {}

    public function sync(
        string $sourceRoot,
        string $docsDir,
        string $version,
        bool $force,
        bool $withExamples,
        bool $dryRun,
    ): AgentDocsSyncResult {
        $previous = $this->manifestStore->load($docsDir) ?? AgentDocsManifest::empty();

        $created = [];
        $updated = [];
        $unchanged = [];
        $skipped = [];
        $backedUp = [];
        $shipped = [];

        foreach ($this->sourceFiles($sourceRoot, $withExamples) as $relative => $sourcePath) {
            $sourceHash = $this->hash($sourcePath);
            $target = $docsDir . '/' . $relative;

            if (!$this->isInside($docsDir, $target)) {
                $skipped[] = $relative;
                continue;
            }

            if (!is_file($target) && !is_link($target)) {
                $created[] = $relative;
                $shipped[$relative] = $sourceHash;
                $this->install($sourcePath, $target, $dryRun);
                continue;
            }

            $targetHash = AgentFileOperations::hash($target);
            if ($targetHash === $sourceHash) {
                $unchanged[] = $relative;
                $shipped[$relative] = $sourceHash;
                continue;
            }

            if ($targetHash !== null && $previous->shippedHash($relative) === $targetHash) {
                // Byte-identical to what we last wrote, so nothing of the user's
                // is at stake: refresh it.
                $updated[] = $relative;
                $shipped[$relative] = $sourceHash;
                $this->install($sourcePath, $target, $dryRun);
                continue;
            }

            if (!$force) {
                $skipped[] = $relative;
                continue;
            }

            $backup = AgentFileOperations::freeBackupName($target);
            $backedUp[$relative] = substr($backup, strlen($docsDir) + 1);
            $shipped[$relative] = $sourceHash;
            if (!$dryRun) {
                AgentFileOperations::rename($target, $backup);
            }

            $this->install($sourcePath, $target, $dryRun);
        }

        if (!$dryRun) {
            $this->manifestStore->save($docsDir, $previous->with($version, $shipped));
        }

        sort($created);
        sort($updated);
        sort($unchanged);
        sort($skipped);
        ksort($backedUp);

        return new AgentDocsSyncResult($created, $updated, $unchanged, $skipped, $backedUp);
    }

    /**
     * What an uninstall removes: the recorded files that are still as the
     * install wrote them.
     */
    public function planRemoval(string $docsDir): AgentDocsRemoval
    {
        $manifest = $this->manifestStore->load($docsDir);
        if (!$manifest instanceof AgentDocsManifest || $this->holdsTheProject($docsDir)) {
            return new AgentDocsRemoval(false);
        }

        $removed = [];
        $kept = [];
        foreach ($manifest->files as $relative => $shippedHash) {
            $path = $docsDir . '/' . $relative;
            if (!is_file($path) || !$this->isInside($docsDir, $path)) {
                continue;
            }

            if (AgentFileOperations::hash($path) === $shippedHash) {
                $removed[] = $relative;
            } else {
                $kept[] = $relative;
            }
        }

        $others = 0;
        foreach ($this->filesIn($docsDir, skipUnreadable: true) as $relative => $_) {
            if ($relative !== AgentManifestStore::FILENAME && $manifest->shippedHash($relative) === null) {
                ++$others;
            }
        }

        return new AgentDocsRemoval(true, $removed, $kept, $others);
    }

    /**
     * Removes the files of the plan, the folders that end up empty by it, and
     * the record of the docs.
     */
    public function remove(string $docsDir, AgentDocsRemoval $plan): void
    {
        foreach ($plan->removed as $relative) {
            $path = $docsDir . '/' . $relative;
            if (!is_file($path)) {
                // A record written by hand can name one file twice.
                continue;
            }

            $parent = (string) realpath(dirname($path));
            AgentFileOperations::delete($path);
            while ($parent !== realpath($docsDir) && AgentFileOperations::deleteEmptyDirectory($parent)) {
                $parent = dirname($parent);
            }
        }

        $manifest = $this->manifestStore->load($docsDir);
        if ($plan->isKnown && $manifest instanceof AgentDocsManifest) {
            $this->manifestStore->save($docsDir, $manifest->withoutDocs());
        }
    }

    /**
     * The docs version recorded in $docsDir, or null when nothing there was
     * installed by a release that writes a manifest.
     */
    public function installedVersion(string $docsDir): ?string
    {
        $manifest = $this->manifestStore->load($docsDir);
        if (!$manifest instanceof AgentDocsManifest || $manifest->version === '') {
            return null;
        }

        return $manifest->version;
    }

    /**
     * Relative path => absolute source path, for every file the sync covers.
     *
     * @return iterable<string, string>
     */
    private function sourceFiles(string $sourceRoot, bool $withExamples): iterable
    {
        $skipTopLevel = $withExamples ? [self::PACK_SUBDIR] : [self::PACK_SUBDIR, self::EXAMPLES_SUBDIR];

        foreach ($this->filesIn($sourceRoot) as $relative => $path) {
            $directories = explode('/', $relative);
            if (!in_array($directories[0], $skipTopLevel, true) && array_intersect($directories, self::LOCAL_DIRECTORIES) === []) {
                yield $relative => $path;
            }
        }
    }

    /**
     * Relative path => absolute path, for every file and link below $directory.
     * No link is followed.
     *
     * @return iterable<string, string>
     */
    private function filesIn(string $directory, bool $skipUnreadable = false): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            $skipUnreadable ? RecursiveIteratorIterator::CATCH_GET_CHILD : 0,
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo) {
                yield str_replace('\\', '/', $iterator->getSubPathname()) => $item->getPathname();
            }
        }
    }

    private function install(string $source, string $target, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        AgentFileOperations::ensureDirectory(dirname($target));
        AgentFileOperations::copy($source, $target);
    }

    private function hash(string $path): string
    {
        return AgentFileOperations::hash($path) ?? throw new RuntimeException(sprintf('Cannot read file: %s', $path));
    }

    /**
     * Whether $path lies in $docsDir once every link is followed.
     */
    private function isInside(string $docsDir, string $path): bool
    {
        $parent = dirname($path);
        while (!file_exists($parent) && $parent !== $docsDir) {
            $parent = dirname($parent);
        }

        return !file_exists($docsDir) || new PathContainment()->isUnder((string) realpath($parent), (string) realpath($docsDir));
    }

    /**
     * True for an `.agents` that links to the project folder or one above it,
     * where any file of the project could pass for one of the docs.
     */
    private function holdsTheProject(string $docsDir): bool
    {
        return new PathContainment()->isUnder((string) realpath(dirname($docsDir)), (string) realpath($docsDir));
    }
}

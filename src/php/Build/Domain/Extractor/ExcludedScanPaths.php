<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Extractor;

use Phel\Shared\PathContainment;

use function dirname;
use function in_array;
use function strlen;

/**
 * Prefixes that should be skipped during a recursive namespace scan. Combines
 * pre-resolved absolute directories with a basename that prunes
 * `<scan_root>/<basename>/` per walk, so a build output never shadows real
 * sources regardless of which scan root the caller passes in.
 *
 * @internal
 */
final class ExcludedScanPaths
{
    /**
     * Segments always pruned from a namespace scan regardless of scan root.
     *
     * `vendor/`, `.git/`, `node_modules/` never carry user Phel sources and
     * dominate descent cost when the scan root is the project root.
     *
     * Agent tooling (Claude Code, Codex, etc.) drops repo clones under a
     * `worktrees/` directory whose `src/phel/` would shadow real sources.
     * Agent config directories can contain examples, scripts, or worktrees
     * whose Phel files must not leak into the host repo's scan.
     */
    private const array ALWAYS_EXCLUDED_SEGMENTS = [
        '/vendor/',
        '/.git/',
        '/node_modules/',
        '/worktrees/',
        '/.agents/',
        '/resources/agents/',
    ];

    /**
     * Basenames of directories always pruned at descent time. Matched against
     * `RecursiveDirectoryIterator` directory entries before recursion to avoid
     * walking subtrees that cannot contain user Phel sources.
     */
    private const array ALWAYS_PRUNED_BASENAMES = [
        'vendor',
        '.git',
        'node_modules',
        'worktrees',
        '.agents',
    ];

    /** @var list<string> */
    private readonly array $absolutePrefixes;

    /** @var list<string> */
    private readonly array $scanRootBasenames;

    private string $scanRoot = '';

    private string $comparableScanRoot = '';

    /**
     * @param list<string> $excludedDirectories absolute paths whose subtree is skipped
     * @param string       $destDirBasename     when non-empty, any `<scan_root>/<basename>/`
     *                                          subtree is skipped per walk
     * @param string       $vendorDirBasename   a configured vendor dir other than `vendor`, skipped
     *                                          the same way: a root-layout scan must not reach its
     *                                          libraries, which are scanned as their own roots
     */
    public function __construct(
        array $excludedDirectories = [],
        string $destDirBasename = '',
        string $vendorDirBasename = '',
        private readonly PathContainment $paths = new PathContainment(),
    ) {
        // Phel's own PHP sources (about 1,200 files, no Phel) sit under the
        // internal `src/` that every run scans and every warm run recounts.
        $this->absolutePrefixes = $this->normalizePrefixes([...$excludedDirectories, dirname(__DIR__, 3)]);
        $this->scanRootBasenames = array_values(array_map(
            $paths->comparable(...),
            array_filter([$destDirBasename, $vendorDirBasename], static fn(string $basename): bool => $basename !== ''),
        ));
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * Tests an absolute path against the segments that are always excluded
     * from namespace scans (vendor, .git, node_modules, worktrees, .agents,
     * resources/agents). Stateless: no scan root and no per-instance
     * configuration needed, so caches and other path consumers can reuse
     * the same policy without holding a scan instance.
     */
    public static function isAlwaysExcluded(string $path, PathContainment $paths = new PathContainment()): bool
    {
        $path = $paths->comparable($path);

        return array_any(
            self::ALWAYS_EXCLUDED_SEGMENTS,
            static fn(string $segment): bool => str_contains($path, $segment),
        );
    }

    /**
     * Returns `true` when a directory entry must be skipped at descent time
     * during a recursive scan. Pruning here is much cheaper than discarding
     * files emitted by the underlying iterator.
     */
    public function shouldPruneDirectory(string $basename, string $absolutePath, string $scanRoot): bool
    {
        if (in_array($basename, self::ALWAYS_PRUNED_BASENAMES, true)) {
            return true;
        }

        return $this->contains($absolutePath . DIRECTORY_SEPARATOR, $scanRoot);
    }

    public function contains(string $path, string $scanRoot): bool
    {
        $path = $this->paths->comparable($path);
        if ($scanRoot !== $this->scanRoot) {
            $this->scanRoot = $scanRoot;
            $this->comparableScanRoot = $this->paths->comparable($scanRoot);
        }

        $scanRoot = $this->comparableScanRoot;
        $relative = str_starts_with($path, $scanRoot)
            ? substr($path, strlen($scanRoot))
            : $path;

        foreach (self::ALWAYS_EXCLUDED_SEGMENTS as $segment) {
            if (str_contains($relative, $segment)) {
                return true;
            }
        }

        foreach ($this->absolutePrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        foreach ($this->scanRootBasenames as $basename) {
            $prefix = rtrim($scanRoot, '/') . '/' . $basename . '/';
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    private function normalizePrefixes(array $directories): array
    {
        $prefixes = [];
        foreach ($directories as $dir) {
            if ($dir === '') {
                continue;
            }

            $real = realpath($dir);
            $resolved = $real !== false ? $real : $dir;
            $prefixes[] = rtrim($this->paths->comparable($resolved), '/') . '/';
        }

        return $prefixes;
    }
}

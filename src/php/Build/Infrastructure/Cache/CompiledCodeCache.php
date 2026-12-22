<?php

declare(strict_types=1);

namespace Phel\Build\Infrastructure\Cache;

use Gacela\Framework\Cache\FileCache;
use ParseError;
use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\SourceMap\SupersededSourceMaps;

use function array_flip;
use function count;
use function file_get_contents;
use function function_exists;

use function strlen;
use function token_get_all;

use const TOKEN_PARSE;

/**
 * Caches compiled PHP code keyed by source file path with content-hash
 * validation. Multiple files that share a namespace via `(in-ns ...)`
 * each get their own cache entry, so they do not clobber one another.
 *
 * This class owns the cache policy: the live entry index, LRU eviction, and
 * the put-time PHP-validity gate. It delegates the on-disk concerns to
 * collaborators: {@see CacheIndexFile} serialises the entry index,
 * {@see NamespaceEnvironmentStore} stores per-namespace env data,
 * {@see CachePathResolver} computes paths, {@see AtomicFileWriter} writes
 * files, and {@see CacheDirectory} owns the directory layout.
 *
 * @phpstan-import-type CacheEntry from CacheIndexFile
 * @phpstan-import-type SerializedNamespaceEnvironment from CompilerFacadeInterface
 * @phpstan-import-type DeprecationRecord from CompilerFacadeInterface
 *
 * @internal
 */
final class CompiledCodeCache implements CompiledCodeCacheInterface
{
    use DeferredFlushTrait;

    /** Before the source hash of an entry that is never served. */
    private const string FAILED = 'failed:';

    /** @var array<string, CacheEntry> */
    private array $entries = [];

    /**
     * Source paths invalidated in this process that have not been re-`put`.
     * Used as tombstones so the disk-merge in `CacheIndexFile::save()` cannot
     * resurrect entries that downstream cascades meant to remove.
     *
     * @var array<string, true>
     */
    private array $tombstones = [];

    /**
     * Source paths put or read in this process. A build `(load ...)`s its
     * secondaries into the cache and the `SecondaryFileHarvester` reads them
     * back at the end of the same run; LRU eviction triggered by a later
     * `put` must never delete a file this run still needs, or the build
     * would ship a `(load ...)` with no compiled sibling.
     *
     * @var array<string, true>
     */
    private array $touchedThisProcess = [];

    /**
     * Source paths whose compiled file this process was handed to `require`.
     * Their fns stay defined after an invalidation, and an error report maps
     * each frame through the file's inline source map, so `invalidate` and
     * `clear` drop the entry but keep the file. The next `put` overwrites it,
     * after {@see SupersededSourceMaps} kept the map those frames need.
     * Keyed by source path, holding the compiled path, which `clear` needs
     * after `invalidate` has removed the entry.
     *
     * @var array<string, string>
     */
    private array $servedThisProcess = [];

    private bool $loaded = false;

    private readonly CacheDirectory $directory;

    private readonly CachePathResolver $pathResolver;

    private readonly AtomicFileWriter $fileWriter;

    private readonly CacheIndexFile $indexFile;

    private readonly NamespaceEnvironmentStore $environmentStore;

    public function __construct(
        string $cacheDir,
        string $phelVersion = '',
        private readonly int $maxEntries = 500,
        ?CachePathResolver $pathResolver = null,
        ?AtomicFileWriter $fileWriter = null,
        ?CacheDirectory $directory = null,
        ?CacheIndexFile $indexFile = null,
        ?NamespaceEnvironmentStore $environmentStore = null,
    ) {
        $this->directory = $directory ?? new CacheDirectory($cacheDir);
        $this->pathResolver = $pathResolver ?? new CachePathResolver($cacheDir);
        $this->fileWriter = $fileWriter ?? new AtomicFileWriter();
        $this->indexFile = $indexFile ?? new CacheIndexFile($this->directory, $phelVersion);
        $this->environmentStore = $environmentStore
            ?? new NamespaceEnvironmentStore($this->directory, $this->pathResolver, $this->fileWriter);
    }

    /**
     * Returns the path to the cached compiled PHP file if it exists and
     * matches the source content, or null otherwise.
     *
     * @param string $sourcePath Absolute path to the .phel source file
     * @param string $sourceHash MD5 hash of the source file content
     */
    public function get(string $sourcePath, string $sourceHash): ?string
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();

        $entry = $this->entries[$sourcePath] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry['source_hash'] !== $sourceHash) {
            return null;
        }

        $compiledPath = $this->getCompiledPath($sourcePath, $entry['namespace']);

        if (!file_exists($compiledPath) || !$this->holdsCodeOf($compiledPath, $sourceHash)) {
            return null;
        }

        // PHP already runs other code from this path; requiring the new code
        // there too would leave one path with two source maps.
        if (SupersededSourceMaps::has($compiledPath)) {
            return null;
        }

        $this->entries[$sourcePath]['last_accessed'] = time();
        $this->touchedThisProcess[$sourcePath] = true;
        $this->servedThisProcess[$sourcePath] = $compiledPath;

        return $compiledPath;
    }

    /**
     * Returns true if an entry exists for this source file, regardless
     * of whether the hash matches. Used to distinguish "first build"
     * (no entry at all) from "source changed" (stale entry).
     */
    public function has(string $sourcePath): bool
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();

        return isset($this->entries[$sourcePath]);
    }

    /**
     * Caches compiled PHP code for a source file, with the deprecation
     * notices its compile found so a hit can replay them (#3222).
     *
     * @param list<DeprecationRecord> $deprecations
     */
    public function put(string $sourcePath, string $namespace, string $sourceHash, string $phpCode, array $deprecations = []): void
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();
        $this->directory->ensure();

        $compiledPath = $this->getCompiledPath($sourcePath, $namespace);
        $fullPhpCode = $this->header($sourceHash) . $phpCode;

        if (!$this->isValidPhp($fullPhpCode)) {
            return;
        }

        SupersededSourceMaps::keepBeforeOverwrite($compiledPath, $fullPhpCode);

        if (!$this->fileWriter->write($compiledPath, $fullPhpCode)) {
            return;
        }

        $this->entries[$sourcePath] = [
            'namespace' => $namespace,
            'source_hash' => $sourceHash,
            'compiled_path' => $compiledPath,
            'last_accessed' => time(),
            'deprecations' => $deprecations,
        ];
        $this->touchedThisProcess[$sourcePath] = true;
        unset($this->tombstones[$sourcePath]);

        $this->evictLRU();
        $this->markFlushPending();

        if (function_exists('opcache_compile_file')) {
            @opcache_compile_file($compiledPath);
        }
    }

    public function getDeprecations(string $sourcePath): array
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();

        return $this->entries[$sourcePath]['deprecations'] ?? [];
    }

    /**
     * Returns the path where compiled PHP for a source file would live.
     */
    public function getCompiledPath(string $sourcePath, string $namespace): string
    {
        return $this->pathResolver->compiledPath($namespace, SourceFilePath::normalize($sourcePath), '.php');
    }

    /**
     * Returns the path where namespace-level environment data would live.
     * Environment data (refers/aliases) is shared across all files of the
     * namespace, so it is keyed by namespace alone.
     */
    public function getEnvironmentPath(string $namespace): string
    {
        return $this->environmentStore->path($namespace);
    }

    /**
     * @param SerializedNamespaceEnvironment $envData
     */
    public function putEnvironment(string $namespace, array $envData): void
    {
        $this->environmentStore->put($namespace, $envData);
    }

    /**
     * @return SerializedNamespaceEnvironment|null
     */
    public function getEnvironment(string $namespace): ?array
    {
        return $this->environmentStore->get($namespace);
    }

    /**
     * Invalidates the cached compiled code for a single source file.
     * Environment data for the namespace is NOT removed because other
     * files of the same namespace may still rely on it.
     */
    public function invalidate(string $sourcePath): void
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();

        $entry = $this->entries[$sourcePath] ?? null;
        if ($entry === null) {
            return;
        }

        if (!isset($this->servedThisProcess[$sourcePath])) {
            FileCache::delete($this->getCompiledPath($sourcePath, $entry['namespace']));
        }

        unset($this->entries[$sourcePath], $this->touchedThisProcess[$sourcePath]);
        $this->tombstones[$sourcePath] = true;
        $this->markFlushPending();
    }

    public function markFailed(string $sourcePath, string $namespace, string $sourceHash): void
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();

        $this->entries[$sourcePath] = [
            'namespace' => $namespace,
            'source_hash' => self::FAILED . $sourceHash,
            'compiled_path' => $this->getCompiledPath($sourcePath, $namespace),
            'last_accessed' => time(),
            'deprecations' => [],
        ];
        $this->touchedThisProcess[$sourcePath] = true;
        unset($this->tombstones[$sourcePath]);
        $this->markFlushPending();
    }

    public function hasFailed(string $sourcePath, string $sourceHash): bool
    {
        $sourcePath = SourceFilePath::normalize($sourcePath);
        $this->loadEntries();

        return ($this->entries[$sourcePath]['source_hash'] ?? null) === self::FAILED . $sourceHash;
    }

    /**
     * Clears every cached compiled file and every namespace env file, except
     * the files this process already required, for the reason `invalidate`
     * keeps them. The index forgets them all, so the next run recompiles.
     */
    public function clear(): void
    {
        $served = array_flip($this->servedThisProcess);

        $compiledDir = $this->directory->compiledDir();
        if (is_dir($compiledDir)) {
            $files = glob($compiledDir . '/*.php');
            if ($files !== false) {
                foreach ($files as $file) {
                    if (!isset($served[$file])) {
                        FileCache::delete($file);
                    }
                }
            }
        }

        $this->entries = [];
        $this->tombstones = [];
        $this->touchedThisProcess = [];
        $this->servedThisProcess = [];
        $this->saveEntries();
        $this->clearFlushPending();
        $this->environmentStore->clearMemo();
    }

    /**
     * Flushes the in-memory index to disk if it has unsaved mutations.
     *
     * Registered as a `register_shutdown_function` handler by `put`/
     * `invalidate` so the index is written exactly once per process instead
     * of once per `put`. The underlying {@see CacheIndexFile::save()} keeps
     * its atomic write + `flock` + read-merge-from-disk step, so concurrent
     * `phel test` workers still merge their entries without clobbering one
     * another even though each only writes at shutdown.
     */
    public function save(): void
    {
        if (!$this->isFlushPending()) {
            return;
        }

        $this->saveEntries();
        $this->clearFlushPending();
    }

    /**
     * The file is written at once and the index when the process ends. After a
     * process that a signal stopped, the index can name one version of the
     * source and the file hold the code of another.
     */
    private function holdsCodeOf(string $compiledPath, string $sourceHash): bool
    {
        $header = $this->header($sourceHash);

        return @file_get_contents($compiledPath, length: strlen($header)) === $header;
    }

    /**
     * One line, because the source map of the code starts on the second.
     */
    private function header(string $sourceHash): string
    {
        return '<?php // ' . $sourceHash . "\n";
    }

    private function loadEntries(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->entries = $this->indexFile->load();
        $this->loaded = true;
    }

    private function saveEntries(): void
    {
        $this->entries = $this->indexFile->save($this->entries, $this->tombstones);
    }

    private function isValidPhp(string $phpCode): bool
    {
        try {
            // @phpstan-ignore function.resultUnused (we only care if it throws)
            token_get_all($phpCode, TOKEN_PARSE);
            return true;
        } catch (ParseError) {
            return false;
        }
    }

    /**
     * Evicts least-recently-used entries when the entry count exceeds
     * `$maxEntries`. Removes ~10% of the oldest entries.
     *
     * Entries touched in this process are never evicted: a build loads its
     * secondaries into the cache and the `SecondaryFileHarvester` reads them
     * back at the end of the same run, so dropping one mid-build would ship
     * a `(load ...)` with no compiled sibling. This makes `maxEntries` a soft
     * cap for the current run; stale entries from earlier runs reclaim space
     * on the next process.
     */
    private function evictLRU(): void
    {
        if (count($this->entries) <= $this->maxEntries) {
            return;
        }

        uasort(
            $this->entries,
            /**
             * @param CacheEntry $a
             * @param CacheEntry $b
             */
            static fn(array $a, array $b): int => $a['last_accessed'] <=> $b['last_accessed'],
        );

        $evictCount = max(1, (int) floor($this->maxEntries / 10));

        $evicted = 0;
        foreach (array_keys($this->entries) as $sourcePath) {
            if ($evicted >= $evictCount) {
                break;
            }

            if (isset($this->touchedThisProcess[$sourcePath])) {
                continue;
            }

            $entry = $this->entries[$sourcePath];
            $compiledPath = $this->getCompiledPath($sourcePath, $entry['namespace']);
            FileCache::delete($compiledPath);

            unset($this->entries[$sourcePath]);
            ++$evicted;
        }
    }
}

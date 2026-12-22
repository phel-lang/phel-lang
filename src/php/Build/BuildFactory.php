<?php

declare(strict_types=1);

namespace Phel\Build;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\Health\ModuleHealthCheckInterface;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Build\Application\BuildHealthCheck;
use Phel\Build\Application\BundledNamespaceIndex;
use Phel\Build\Application\CacheClearer;
use Phel\Build\Application\CachedNamespaceExtractor;
use Phel\Build\Application\DependenciesForNamespace;
use Phel\Build\Application\FileCompiler;
use Phel\Build\Application\FileEvaluator;
use Phel\Build\Application\MissingRequireReporter;
use Phel\Build\Application\NamespaceExtractor;
use Phel\Build\Application\NamespaceScanRefresher;
use Phel\Build\Application\ProjectCompiler;
use Phel\Build\Application\UnresolvedRequireError;
use Phel\Build\Domain\Cache\NamespaceCacheInterface;
use Phel\Build\Domain\Cache\ScanIndexCacheInterface;
use Phel\Build\Domain\Compile\CompiledSecondaryStore;
use Phel\Build\Domain\Compile\CompiledTargetPathResolver;
use Phel\Build\Domain\Compile\FileCompilerInterface;
use Phel\Build\Domain\Compile\Output\EntryPointPhpFile;
use Phel\Build\Domain\Compile\Output\EntryPointPhpFileInterface;
use Phel\Build\Domain\Compile\Output\NamespacePathTransformer;
use Phel\Build\Domain\Compile\SecondaryFileHarvester;
use Phel\Build\Domain\Extractor\ExcludedScanPaths;
use Phel\Build\Domain\Extractor\FirstFormExtractor;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\Extractor\NamespaceSorterInterface;
use Phel\Build\Domain\Extractor\SourcePathResolver;
use Phel\Build\Domain\Extractor\TopologicalNamespaceSorter;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Build\Infrastructure\Cache\CompiledCodeCache;
use Phel\Build\Infrastructure\Cache\DependencyTracker;
use Phel\Build\Infrastructure\Cache\EnvCacheFingerprint;
use Phel\Build\Infrastructure\Cache\PhpNamespaceCache;
use Phel\Build\Infrastructure\Cache\PhpScanIndexCache;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\VersionResolver;

/**
 * @extends AbstractFactory<BuildConfig>
 *
 * @internal
 */
#[ServiceMap(method: 'getConfig', className: BuildConfig::class)]
final class BuildFactory extends AbstractFactory
{
    private ?string $cacheEnvFingerprint = null;

    public function createProjectCompiler(): ProjectCompiler
    {
        return new ProjectCompiler(
            $this->createNamespaceExtractor(),
            $this->createFileCompiler(),
            $this->getCompilerFacade(),
            $this->getCommandFacade(),
            $this->createMainPhpEntryPointFile(),
            $this->getConfig(),
            $this->createSecondaryFileHarvester(),
            $this->createFileIo(),
            $this->cacheEnvFingerprint(),
        );
    }

    public function createDependenciesForNamespace(): DependenciesForNamespace
    {
        return new DependenciesForNamespace(
            $this->createNamespaceExtractor(),
            $this->createBundledNamespaceIndex(),
            $this->createMissingRequireReporter(),
            $this->getCommandFacade(),
        );
    }

    public function createUnresolvedRequireError(): UnresolvedRequireError
    {
        return new UnresolvedRequireError(
            $this->createBundledNamespaceIndex(),
            $this->createMissingRequireReporter(),
        );
    }

    public function createMissingRequireReporter(): MissingRequireReporter
    {
        return new MissingRequireReporter($this->getCompilerFacade());
    }

    public function createBundledNamespaceIndex(): BundledNamespaceIndex
    {
        return new BundledNamespaceIndex(
            $this->createNamespaceExtractor(),
            $this->getCommandFacade(),
            $this->getCompilerFacade(),
        );
    }

    public function createFileCompiler(): FileCompilerInterface
    {
        return new FileCompiler(
            $this->getCompilerFacade(),
            $this->createNamespaceExtractor(),
            $this->createFileIo(),
            $this->getConfig()->getOptimizationLevel(),
            $this->getConfig()->shouldStripSymbolMeta(),
        );
    }

    public function createFileEvaluator(): FileEvaluator
    {
        $optimizationLevel = $this->getConfig()->getOptimizationLevel();

        // `singleton()` so repeated `(load ...)` calls reuse one
        // evaluator, otherwise each fresh `new BuildFacade()` would
        // rebuild its dependency tree and the on-disk compiled-code
        // index would be re-included per load. One for each directory of
        // compiled code: the level and a build can change within a process.
        return $this->singleton(
            FileEvaluator::class . '@' . $this->compiledCodeDirectory(),
            fn(): FileEvaluator => new FileEvaluator(
                $this->getCompilerFacade(),
                $this->createNamespaceExtractor(),
                $this->createCompiledCodeCache(),
                $this->createFirstFormExtractor(),
                $this->createDependencyTracker(),
                $optimizationLevel,
                $this->createCompiledSecondaryStore(),
                $this->cacheEnvFingerprint(),
            ),
        );
    }

    public function createNamespaceScanRefresher(): NamespaceScanRefresher
    {
        return new NamespaceScanRefresher($this->createNamespaceExtractor());
    }

    public function createNamespaceExtractor(): NamespaceExtractorInterface
    {
        return $this->singleton(
            NamespaceExtractorInterface::class,
            function (): NamespaceExtractorInterface {
                $excludedPaths = $this->createExcludedScanPaths();

                $innerExtractor = new NamespaceExtractor(
                    $this->getCompilerFacade(),
                    $this->createNamespaceSorter(),
                    $this->createFileIo(),
                    $excludedPaths,
                );

                if (!$this->getConfig()->isNamespaceCacheEnabled()) {
                    return $innerExtractor;
                }

                return new CachedNamespaceExtractor(
                    $innerExtractor,
                    $this->createNamespaceCache(),
                    $this->createNamespaceSorter(),
                    $excludedPaths,
                    $this->createScanIndexCache(),
                );
            },
        );
    }

    public function createCacheClearer(): CacheClearer
    {
        return new CacheClearer(
            $this->getConfig()->getTempDir(),
            $this->getConfig()->getCacheDir(),
            $this->getConfig()->getOpcacheDir(),
            $this->getConfig()->getAppRootDir(),
        );
    }

    public function createBuildHealthCheck(): ModuleHealthCheckInterface
    {
        return new BuildHealthCheck(
            $this->getConfig()->getCacheDir(),
            $this->getCommandFacade()->getOutputDirectory(),
            $this->getCommandFacade()->getSourceDirectories(),
        );
    }

    public function getCompilerFacade(): CompilerFacadeInterface
    {
        return $this->getProvidedDependency(CompilerFacadeInterface::class);
    }

    public function getCommandFacade(): CommandFacadeInterface
    {
        return $this->getProvidedDependency(CommandFacadeInterface::class);
    }

    /**
     * The index only flushes at shutdown ({@see Infrastructure\Cache\DeferredFlushTrait}). A parent
     * about to hand work to subprocesses flushes it early so they see its
     * entries, and a program before it starts to run, since a signal can stop
     * it. Same singleton the evaluator writes through, so nothing is lost.
     */
    public function flushCompiledCodeCache(): void
    {
        // The graph first: stopped between the two, an entry without its edges
        // would never be compiled again when a file it depends on changes.
        $this->createDependencyTracker()?->save();
        $this->createCompiledCodeCache()?->save();
    }

    private function createSecondaryFileHarvester(): SecondaryFileHarvester
    {
        return new SecondaryFileHarvester(
            new CompiledTargetPathResolver($this->getCompilerFacade()),
            $this->createFileIo(),
            $this->createCompiledSecondaryStore(),
            $this->getConfig()->shouldStripSymbolMeta(),
        );
    }

    private function createCompiledSecondaryStore(): CompiledSecondaryStore
    {
        // Shared: the FileEvaluator writes into it what the harvester reads.
        return $this->singleton(
            CompiledSecondaryStore::class,
            static fn(): CompiledSecondaryStore => new CompiledSecondaryStore(),
        );
    }

    /**
     * Memoized, so a `putenv` between two of its readers does not give them two
     * different fingerprints.
     */
    private function cacheEnvFingerprint(): string
    {
        return $this->cacheEnvFingerprint ??= EnvCacheFingerprint::of($this->getConfig()->getCacheEnvVars());
    }

    private function createCompiledCodeCache(): ?CompiledCodeCache
    {
        $directory = $this->compiledCodeDirectory();

        return $this->singleton(
            CompiledCodeCache::class . '@' . $directory,
            fn(): ?CompiledCodeCache => $this->buildCompiledCodeCache($directory),
        );
    }

    /**
     * A directory for each optimization level, since a source compiles to other
     * code at each. With one for all, `phel watch` and `phel mutate`, which run
     * at level 0, and `phel run` at level 2 would overwrite each other's files
     * and compile the whole project again at every switch.
     *
     * And one for builds. In a file that goes into an artifact a call keeps the
     * function it found first, so in a program it would miss a redefinition.
     */
    private function compiledCodeDirectory(): string
    {
        $isForArtifact = BuildFacade::isBuildMode() && !BuildFacade::isLoadingDependencies();
        $level = $this->getConfig()->getOptimizationLevel();

        return $this->getConfig()->getCacheDir() . ($isForArtifact ? '/build' : '') . ($level > 0 ? '/O' . $level : '');
    }

    private function buildCompiledCodeCache(string $directory): ?CompiledCodeCache
    {
        if (!$this->getConfig()->isCompiledCodeCacheEnabled()) {
            return null;
        }

        return new CompiledCodeCache(
            $directory,
            VersionResolver::current(),
        );
    }

    private function createDependencyTracker(): ?DependencyTracker
    {
        $directory = $this->compiledCodeDirectory();

        return $this->singleton(
            DependencyTracker::class . '@' . $directory,
            fn(): ?DependencyTracker => $this->getConfig()->isCompiledCodeCacheEnabled()
                ? new DependencyTracker($directory)
                : null,
        );
    }

    private function createNamespaceCache(): NamespaceCacheInterface
    {
        return new PhpNamespaceCache($this->getConfig()->getNamespaceCacheFile());
    }

    private function createScanIndexCache(): ScanIndexCacheInterface
    {
        return new PhpScanIndexCache($this->getConfig()->getScanIndexCacheFile());
    }

    private function createMainPhpEntryPointFile(): EntryPointPhpFileInterface
    {
        return new EntryPointPhpFile(
            $this->getConfig()->getPhelBuildConfig(),
            $this->createNamespacePathTransformer(),
            $this->getConfig()->getAppRootDir(),
            $this->getConfig()->getVendorDir(),
            $this->createFileIo(),
        );
    }

    private function createNamespaceSorter(): NamespaceSorterInterface
    {
        return new TopologicalNamespaceSorter();
    }

    /**
     * Generated output and cache writes must not join the source scan. A cache
     * containing a namespace scan root stays visible rather than hiding code.
     */
    private function createExcludedScanPaths(): ExcludedScanPaths
    {
        $outputDirectory = $this->getCommandFacade()->getOutputDirectory();
        $cacheDirectory = $this->getConfig()->getCacheDir();
        $cacheDirectory = SourcePathResolver::resolve($cacheDirectory) ?? $cacheDirectory;

        $cachePrefix = rtrim($cacheDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $containsScanRoot = array_any(
            $this->getCommandFacade()->getAllPhelDirectories(),
            static function (string $root) use ($cachePrefix): bool {
                $root = SourcePathResolver::resolve($root) ?? $root;

                return str_starts_with(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $cachePrefix);
            },
        );

        return new ExcludedScanPaths(
            excludedDirectories: $containsScanRoot ? [$outputDirectory] : [$outputDirectory, $cacheDirectory],
            destDirBasename: basename($outputDirectory),
            vendorDirBasename: basename($this->getConfig()->getVendorDir()),
        );
    }

    private function createFileIo(): FileContentsIoInterface
    {
        return new SystemFileIo();
    }

    private function createNamespacePathTransformer(): NamespacePathTransformer
    {
        return new NamespacePathTransformer();
    }

    private function createFirstFormExtractor(): FirstFormExtractor
    {
        return new FirstFormExtractor();
    }
}

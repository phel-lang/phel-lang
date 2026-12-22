<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\BuildConfigInterface;
use Phel\Build\BuildFacade;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Build\Domain\Compile\ArtifactSourcePath;
use Phel\Build\Domain\Compile\ArtifactSourcePaths;
use Phel\Build\Domain\Compile\CompiledTargetPathResolver;
use Phel\Build\Domain\Compile\FileCompilerInterface;
use Phel\Build\Domain\Compile\Output\EntryPointPhpFileInterface;
use Phel\Build\Domain\Compile\SecondaryFileHarvester;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Lang\LoadClasspath;
use Phel\Shared\BuildOptions;
use Phel\Shared\CompiledFile;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\OptimizationLevel;
use Phel\Shared\PathContainment;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use Phel\Shared\SourceMap\SourceMapSiblings;
use RuntimeException;

use function dirname;
use function filemtime;
use function function_exists;
use function getenv;
use function putenv;
use function sprintf;
use function strlen;
use function strtolower;
use function time;

/**
 * @internal
 */
final readonly class ProjectCompiler
{
    /**
     * Marker file in the output directory recording the optimization level of
     * the last build. The incremental cache only compares mtimes, so without
     * this record a level change would silently reuse stale output.
     */
    private const string OPTIMIZATION_LEVEL_FILE = '.phel-optimization-level';

    /**
     * Marker file recording that the last build stripped symbol meta. A
     * stripped target file must never be reused as cache by a non-strip
     * build (its `require_once` would register defs without meta, degrading
     * downstream inference), and vice versa — flipping the flag forces a
     * full recompile, same pattern as the optimization-level marker.
     */
    private const string STRIP_SYMBOL_META_FILE = '.phel-strip-symbol-meta';

    /**
     * Marker file recording the fingerprint of the declared `cache-env-vars`
     * of the last build. Reusing a target by mtime alone would ship the macro
     * expansion of the previous environment (#3236) — and worse, the reused
     * primary `(load ...)`s a secondary that the compiled-code cache no longer
     * has under the new fingerprint, which recompiles it standalone against a
     * half-registered registry and fails the build.
     */
    private const string CACHE_ENV_FINGERPRINT_FILE = '.phel-cache-env-fingerprint';

    private const string INCOMPLETE_BUILD_FILE = '.phel-incomplete';

    private CompiledTargetPathResolver $targetPathResolver;

    public function __construct(
        private NamespaceExtractorInterface $namespaceExtractor,
        private FileCompilerInterface $fileCompiler,
        private CompilerFacadeInterface $compilerFacade,
        private CommandFacadeInterface $commandFacade,
        private EntryPointPhpFileInterface $entryPointPhpFile,
        private BuildConfigInterface $config,
        private SecondaryFileHarvester $secondaryFileHarvester,
        private FileContentsIoInterface $fileIo,
        private LoadedSources $loadedSources,
        private string $cacheEnvFingerprint = '',
        private PathContainment $paths = new PathContainment(),
    ) {
        $this->targetPathResolver = new CompiledTargetPathResolver($compilerFacade, $paths);
    }

    /**
     * @return list<CompiledFile>
     */
    public function compileProject(BuildOptions $buildOptions): array
    {

        $srcDirectories = [
            ...$this->commandFacade->getSourceDirectories(),
            ...$this->commandFacade->getVendorSourceDirectories(),
        ];

        $dest = $this->commandFacade->getOutputDirectory();
        $level = $buildOptions->getOptimizationLevel();
        if ($level === null) {
            return $this->compileFromTo($srcDirectories, $dest, $buildOptions);
        }

        // The build runs what it compiles, and that compiles each file a
        // `(load ...)` pulls in, which knows nothing of the build options.
        $previous = getenv(OptimizationLevel::PIN_ENV);
        OptimizationLevel::pin($level);
        try {
            return $this->compileFromTo($srcDirectories, $dest, $buildOptions);
        } finally {
            putenv(OptimizationLevel::PIN_ENV . ($previous === false ? '' : '=' . $previous));
        }
    }

    /**
     * @param list<string> $srcDirectories
     *
     * @return list<CompiledFile>
     */
    private function compileFromTo(array $srcDirectories, string $dest, BuildOptions $buildOptions): array
    {
        // Initialize the GlobalEnvironment before loading cached files.
        // This ensures Phel::clear() is called before any definitions are registered,
        // preventing definitions from being lost when compilation is triggered later.
        $this->compilerFacade->initializeGlobalEnvironment();

        // Publish the classpath so runtime `(load ...)` emissions can resolve
        // sibling files during compile-time statement evaluation.
        LoadClasspath::publish($srcDirectories);

        $optimizationLevel = $buildOptions->getOptimizationLevel() ?? $this->config->getOptimizationLevel();
        $stripSymbolMeta = $this->config->shouldStripSymbolMeta();
        $expectSourceMap = $buildOptions->isSourceMapEnabled() && !$stripSymbolMeta;
        $buildSettingsChanged = $this->storedOptimizationLevel($dest) !== $optimizationLevel
            || $this->storedStripSymbolMeta($dest) !== $stripSymbolMeta
            || $this->storedCacheEnvFingerprint($dest) !== $this->cacheEnvFingerprint
            || is_file($dest . '/' . self::INCOMPLETE_BUILD_FILE);

        $namespaceInformation = $this->namespaceExtractor->getNamespacesFromDirectories($srcDirectories, failOnInvalidNsForm: true);
        $this->assertDistinctNamespaces($namespaceInformation);
        $sourcePaths = $this->artifactSourcePaths($namespaceInformation, $dest, $srcDirectories);
        // A failed pass can leave fresh timestamps on a mix of old and new macro expansions.
        $this->storeMarker($dest, self::INCOMPLETE_BUILD_FILE, '1');
        $previousSources = ArtifactSourcePath::setOriginalSources($sourcePaths->originalSources());
        $this->secondaryFileHarvester->start();
        try {
            /** @var list<CompiledFile> $result */
            $result = [];
            // Dependency-ordered, so checking direct requires against this set
            // cascades transitively in one pass (see dependsOnRecompiled).
            /** @var array<string, true> $recompiledNamespaces */
            $recompiledNamespaces = [];
            foreach ($namespaceInformation as $info) {
                if ($this->shouldIgnoreNs($info)) {
                    continue;
                }

                // Secondary `(in-ns ...)` files are pulled in by the primary's
                // `(load ...)` during build-time evaluation; that run keeps
                // their compiled output. It is written below, so we don't
                // recompile them standalone, which would re-run macro
                // expansions against a partially-ready registry.
                if (!$info->isPrimaryDefinition()) {
                    continue;
                }

                $targetFile = $dest . '/' . $this->targetPathResolver->resolve($info, $srcDirectories);
                $targetDir = dirname($targetFile);
                if (!file_exists($targetDir) && !mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
                    throw new RuntimeException(sprintf('Directory "%s" was not created', $targetDir));
                }

                if (!$buildSettingsChanged
                    && !$this->dependsOnRecompiled($info, $recompiledNamespaces)
                    && $this->canUseCache($buildOptions, $targetFile, $info, $expectSourceMap)
                ) {
                    $source = $info->getFile();
                    $file = $this->loadedSources->start($info, SourceFilePath::normalize($source), $this->fileIo->getContents($source), $optimizationLevel);
                    BuildFacade::enableBuildMode();
                    ob_start();
                    try {
                        /** @psalm-suppress UnresolvableInclude */
                        require_once $targetFile;
                    } finally {
                        ob_end_clean();
                        BuildFacade::disableBuildMode();
                    }

                    $this->loadedSources->finish($file);

                    $result[] = new CompiledFile(
                        $info->getFile(),
                        $targetFile,
                        $info->getNamespace(),
                        cached: true,
                    );

                    continue;
                }

                $compiledAt = time();
                $result[] = $this->fileCompiler->compileFile(
                    $info->getFile(),
                    $targetFile,
                    $buildOptions->isSourceMapEnabled(),
                    $optimizationLevel,
                );

                touch($targetFile, $this->cacheStamp($info->getFile(), $compiledAt));
                $recompiledNamespaces[$info->getNamespace()] = true;
            }

            $this->storeOptimizationLevel($dest, $optimizationLevel);
            $this->storeStripSymbolMeta($dest, $stripSymbolMeta);
            $this->storeCacheEnvFingerprint($dest);
            $this->harvestSecondaries($namespaceInformation, $dest, $srcDirectories, $buildOptions->isSourceMapEnabled());
            $this->rewriteArtifactSourcePaths($sourcePaths);

            if ($this->config->shouldCreateEntryPointPhpFile()) {
                $this->entryPointPhpFile->createFile();
            }

            $this->storeMarker($dest, self::INCOMPLETE_BUILD_FILE, null);

            return $result;
        } finally {
            $this->secondaryFileHarvester->finish();
            ArtifactSourcePath::setOriginalSources($previousSources);
        }
    }

    /**
     * @param list<NamespaceInformation> $namespaceInformation
     */
    private function assertDistinctNamespaces(array $namespaceInformation): void
    {
        $namespaces = [];
        foreach ($namespaceInformation as $info) {
            if ($this->shouldIgnoreNs($info)) {
                continue;
            }

            $phpNamespace = $this->compilerFacade->encodeNs($info->getNamespace());
            $key = strtolower($phpNamespace);
            $existing = $namespaces[$key] ?? null;
            if ($existing instanceof NamespaceInformation
                && Munge::canonicalNs($existing->getNamespace()) !== Munge::canonicalNs($info->getNamespace())
            ) {
                throw new RuntimeException(sprintf(
                    'Namespace output collision: "%s" (%s) and "%s" (%s) both compile to PHP namespace "%s".',
                    $existing->getNamespace(),
                    $existing->getFile(),
                    $info->getNamespace(),
                    $info->getFile(),
                    $phpNamespace,
                ));
            }

            $namespaces[$key] ??= $info;
        }
    }

    /**
     * @param list<NamespaceInformation> $namespaceInformation
     * @param list<string>               $srcDirectories
     */
    private function harvestSecondaries(
        array $namespaceInformation,
        string $dest,
        array $srcDirectories,
        bool $enableSourceMaps,
    ): void {
        $primaryFiles = [];
        foreach ($namespaceInformation as $info) {
            if ($info->isPrimaryDefinition()) {
                $primaryFiles[$info->getNamespace()] = $info->getFile();
            }
        }

        foreach ($namespaceInformation as $info) {
            if ($info->isPrimaryDefinition()) {
                continue;
            }

            if ($this->shouldIgnoreNs($info)) {
                continue;
            }

            $this->secondaryFileHarvester->harvest(
                $info,
                $dest,
                $srcDirectories,
                $primaryFiles[$info->getNamespace()] ?? null,
                $enableSourceMaps,
            );
        }
    }

    /**
     * @param list<NamespaceInformation> $namespaceInformation
     * @param list<string>               $sourceDirectories
     */
    private function artifactSourcePaths(array $namespaceInformation, string $dest, array $sourceDirectories): ArtifactSourcePaths
    {
        $primaries = [];
        foreach ($namespaceInformation as $info) {
            if ($info->isPrimaryDefinition()) {
                $primaries[$info->getNamespace()] = $info->getFile();
            }
        }

        $compiled = [];
        foreach ($namespaceInformation as $info) {
            if ($this->shouldIgnoreNs($info)) {
                continue;
            }

            $compiled[$info->getFile()] = $dest . '/' . $this->targetPathResolver->resolve(
                $info,
                $sourceDirectories,
                $primaries[$info->getNamespace()] ?? null,
            );
        }

        return new ArtifactSourcePaths($compiled);
    }

    private function rewriteArtifactSourcePaths(ArtifactSourcePaths $sourcePaths): void
    {
        foreach ($sourcePaths->compiledFiles() as $file) {
            if (!is_file($file)) {
                continue;
            }

            $code = file_get_contents($file);
            if ($code === false) {
                throw new RuntimeException('Unable to read compiled file ' . $file);
            }

            $mapFile = SourceMapSiblings::mapFile($file);
            $mappings = is_file($mapFile) ? file_get_contents($mapFile) : '';
            if ($mappings === false) {
                throw new RuntimeException('Unable to read source map ' . $mapFile);
            }

            $portable = $sourcePaths->rewriteWithMap($code, $file, $mappings);
            if ($portable['code'] === $code) {
                continue;
            }

            $mtime = $this->getFileMtime($file);
            $this->fileIo->putContents($file, $portable['code']);
            if ($portable['map'] !== $mappings) {
                $this->fileIo->putContents($mapFile, $portable['map']);
            }

            touch($file, $mtime);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
        }
    }

    private function shouldIgnoreNs(NamespaceInformation $info): bool
    {
        return array_any($this->config->getPathsToIgnore(), fn(string $path): bool => $this->paths->contains($info->getFile(), $path));
    }

    /**
     * Cache hits on mtime alone, so a dependent with an unchanged source but a
     * recompiled requirement must still recompile — else it keeps a stale macro
     * expansion baked in.
     *
     * @param array<string, true> $recompiledNamespaces
     */
    private function dependsOnRecompiled(NamespaceInformation $info, array $recompiledNamespaces): bool
    {
        return array_any(
            $info->getDependencies(),
            static fn(string $dependency): bool => isset($recompiledNamespaces[$dependency]),
        );
    }

    private function canUseCache(
        BuildOptions $buildOptions,
        string $targetFile,
        NamespaceInformation $info,
        bool $expectSourceMap,
    ): bool {
        if (!$buildOptions->isCacheEnabled()
            || !is_file($targetFile)
            || $this->getFileMtime($targetFile) !== $this->getFileMtime($info->getFile())
            || !$this->isBuiltByThisVersion($targetFile)
        ) {
            return false;
        }

        $map = SourceMapSiblings::mapFile($targetFile);
        if ($expectSourceMap ? !is_file($map) : file_exists($map)) {
            return false;
        }

        return array_all($this->config->getPathsToAvoidCache(), fn(string $path): bool => !$this->paths->contains($targetFile, $path));
    }

    private function isBuiltByThisVersion(string $targetFile): bool
    {
        $head = @file_get_contents($targetFile, length: strlen(BuiltFilePreamble::prepend('')));

        return $head !== false && BuiltFilePreamble::isCurrent($head);
    }

    // A source not older than its compile's second may have changed after the read, so its target never matches.
    private function cacheStamp(string $sourceFile, int $compiledAt): int
    {
        $sourceMtime = $this->getFileMtime($sourceFile);

        return $sourceMtime < $compiledAt ? $sourceMtime : 0;
    }

    private function storedOptimizationLevel(string $dest): int
    {
        $file = $dest . '/' . self::OPTIMIZATION_LEVEL_FILE;

        return is_file($file) ? (int) file_get_contents($file) : 0;
    }

    private function storeOptimizationLevel(string $dest, int $level): void
    {
        // Level 0 leaves no marker, keeping default builds byte-identical.
        $this->storeMarker($dest, self::OPTIMIZATION_LEVEL_FILE, $level === 0 ? null : (string) $level);
    }

    private function storedStripSymbolMeta(string $dest): bool
    {
        return is_file($dest . '/' . self::STRIP_SYMBOL_META_FILE);
    }

    private function storeStripSymbolMeta(string $dest, bool $strip): void
    {
        // No marker for default builds, mirroring the optimization-level file.
        $this->storeMarker($dest, self::STRIP_SYMBOL_META_FILE, $strip ? '1' : null);
    }

    private function storedCacheEnvFingerprint(string $dest): string
    {
        $file = $dest . '/' . self::CACHE_ENV_FINGERPRINT_FILE;

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    private function storeCacheEnvFingerprint(string $dest): void
    {
        // A project declaring nothing leaves no marker, so its output tree is
        // byte-identical to one built before the option existed.
        $this->storeMarker(
            $dest,
            self::CACHE_ENV_FINGERPRINT_FILE,
            $this->cacheEnvFingerprint === '' ? null : $this->cacheEnvFingerprint,
        );
    }

    /**
     * Write a build-settings marker file, or delete it when `$content` is
     * null (the setting is at its default and must leave no trace).
     */
    private function storeMarker(string $dest, string $name, ?string $content): void
    {
        $file = $dest . '/' . $name;

        if ($content === null) {
            $this->fileIo->removeFile($file);

            return;
        }

        if (!is_dir($dest) && !mkdir($dest, 0777, true) && !is_dir($dest)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $dest));
        }

        $this->fileIo->putContents($file, $content);
    }

    private function getFileMtime(string $file): int
    {
        $mtime = filemtime($file);

        if ($mtime === false) {
            throw new RuntimeException(sprintf('Unable to read file modification time for "%s".', $file));
        }

        return $mtime;
    }
}

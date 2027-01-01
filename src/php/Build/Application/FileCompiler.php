<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Closure;
use ParseError;
use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Build\Domain\Compile\Artifact;
use Phel\Build\Domain\Compile\ArtifactWriter;
use Phel\Build\Domain\Compile\BuildMode;
use Phel\Build\Domain\Compile\CompiledCode;
use Phel\Build\Domain\Compile\FileCompilerInterface;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Shared\CompiledFile;
use Phel\Shared\CompileOptions;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Throwable;

use function array_keys;
use function realpath;

/**
 * Compiles the primary file of a namespace for an artifact, and runs it, since
 * the files after it need its definitions.
 *
 * @internal
 */
final readonly class FileCompiler implements FileCompilerInterface
{
    /**
     * The compile cache has code of another kind for the same file, which a
     * program runs.
     */
    private const string KIND = 'artifact-';

    /**
     * @param Closure(): ?CompiledCodeCacheInterface $cache asked for while a file is compiled: a build has its own, and one for each level
     */
    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
        private NamespaceExtractorInterface $namespaceExtractor,
        private FileContentsIoInterface $fileIo,
        private LoadedSources $loadedSources,
        private ArtifactWriter $artifactWriter,
        private Closure $cache,
        private int $defaultOptimizationLevel = CompileOptions::DEFAULT_OPTIMIZATION_LEVEL,
    ) {}

    public function compileFile(
        string $src,
        string $dest,
        bool $enableSourceMaps,
        ?int $optimizationLevel = null,
        bool $enableCache = false,
    ): CompiledFile {
        $artifact = new Artifact($dest, $this->fileIo->getContents($src), $enableSourceMaps);
        $namespaceInfo = $this->namespaceExtractor->getNamespaceFromFile($src);
        $namespace = $namespaceInfo->getNamespace();
        $file = $this->loadedSources->start(
            $namespaceInfo,
            SourceFilePath::normalize($src),
            $artifact->phelCode,
            $optimizationLevel ?? $this->defaultOptimizationLevel,
        );

        BuildMode::enable();
        ob_start();
        try {
            $isCached = $enableCache && $this->loadFromCache($src, $namespace, $file, $artifact);
            if (!$isCached) {
                $this->compile($src, $namespace, $file, $artifact);
            }
        } catch (Throwable $throwable) {
            $this->loadedSources->fail($file);

            throw $throwable;
        } finally {
            ob_end_clean();
            BuildMode::disable();
        }

        $this->loadedSources->finish($file);

        return new CompiledFile($src, $dest, $namespace, $isCached);
    }

    private function loadFromCache(string $src, string $namespace, LoadingFile $file, Artifact $artifact): bool
    {
        $cache = ($this->cache)();
        $key = $this->loadedSources->key($file);
        if (!$cache instanceof CompiledCodeCacheInterface || $key === null) {
            return false;
        }

        $entry = $cache->find($src, $namespace, self::KIND . $key);
        if (!$entry instanceof CompiledEntry || !$this->loadedSources->isCurrent($file, $entry)) {
            return false;
        }

        if (!new CachedTypes($this->compilerFacade)->reserve($entry)) {
            return false;
        }

        $this->loadedSources->noteUses($file, array_keys($entry->uses));
        $this->compilerFacade->restoreNamespaceEnvironmentData($namespace, $entry->environment);
        $code = CompiledCode::fromCacheFile($this->fileIo->getContents($cache->getCompiledPath($src, $namespace)));
        try {
            $this->artifactWriter->writeAndLoad($artifact, $code, isLoaded: false);
        } catch (ParseError $parseError) {
            // A damaged file did not start to run.
            if (realpath($parseError->getFile()) === realpath($artifact->target)) {
                return false;
            }

            throw $parseError;
        }

        if (!$this->loadedSources->confirm($file, $entry)) {
            $cache->remove($src, $namespace);

            return false;
        }

        $this->compilerFacade->replayDeprecations($entry->deprecations);

        return true;
    }

    private function compile(string $src, string $namespace, LoadingFile $file, Artifact $artifact): void
    {
        $result = $this->compilerFacade->compile($artifact->phelCode, new CompileOptions()
            ->setSource($src)
            ->setIsEnabledSourceMaps(true)
            ->setOptimizationLevel($file->optimizationLevel));

        $uses = $this->loadedSources->noteUses($file, $result->getUsedNamespaces());
        $key = $this->loadedSources->key($file);
        if ($key !== null) {
            ($this->cache)()?->put($src, $namespace, new CompiledEntry(
                self::KIND . $key,
                $file->loadedBefore,
                $file->loads,
                $uses,
                $this->compilerFacade->getNamespaceEnvironmentData($namespace),
                $result->getDeprecations(),
                $result->getDeclaredTypes(),
            ), $result->getCodeWithSourceMap());
        }

        $this->artifactWriter->writeAndLoad($artifact, new CompiledCode($result->getPhpCode(), $result->getSourceMap()), isLoaded: true);
    }
}

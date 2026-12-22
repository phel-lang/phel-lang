<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\BuildFacade;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Build\Domain\Compile\FileCompilerInterface;
use Phel\Build\Domain\Compile\SymbolMetaStripper;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Shared\CompiledFile;
use Phel\Shared\CompileOptions;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use Phel\Shared\SourceMap\SourceMapSiblings;
use Throwable;

use function function_exists;

/**
 * @internal
 */
final readonly class FileCompiler implements FileCompilerInterface
{
    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
        private NamespaceExtractorInterface $namespaceExtractor,
        private FileContentsIoInterface $fileIo,
        private LoadedSources $loadedSources,
        private int $defaultOptimizationLevel = CompileOptions::DEFAULT_OPTIMIZATION_LEVEL,
        private bool $stripSymbolMeta = false,
    ) {}

    public function compileFile(string $src, string $dest, bool $enableSourceMaps, ?int $optimizationLevel = null): CompiledFile
    {
        $phelCode = $this->fileIo->getContents($src);
        $optimizationLevel ??= $this->defaultOptimizationLevel;
        $namespaceInfo = $this->namespaceExtractor->getNamespaceFromFile($src);

        $options = new CompileOptions()
            ->setSource($src)
            ->setIsEnabledSourceMaps($enableSourceMaps)
            ->setOptimizationLevel($optimizationLevel);

        $file = $this->loadedSources->start($namespaceInfo, SourceFilePath::normalize($src), $phelCode, $optimizationLevel);
        BuildFacade::enableBuildMode();
        ob_start();
        try {
            $result = $this->compilerFacade->compile($phelCode, $options);
        } catch (Throwable $throwable) {
            $this->loadedSources->fail($file);

            throw $throwable;
        } finally {
            ob_end_clean();
            BuildFacade::disableBuildMode();
        }

        $this->loadedSources->noteUses($file, $result->getUsedNamespaces());
        $this->loadedSources->finish($file);

        $phpCode = $result->getPhpCode();
        if ($this->stripSymbolMeta) {
            // Strip only what gets written: the definitions were already
            // evaluated (with full meta) into the registry during compile,
            // so downstream namespaces in this build still see the meta.
            $phpCode = SymbolMetaStripper::strip($phpCode);
        }

        $phpCode = BuiltFilePreamble::prepend($phpCode);

        $this->fileIo->putContents($dest, $phpCode);
        $this->writeSourceReference($dest, $phelCode);
        // Stripping shifts line numbers, so a source map computed from the
        // unstripped emission would mislead; drop it alongside the meta.
        $this->writeSourceMap($dest, $result->getSourceMap(), $enableSourceMaps && !$this->stripSymbolMeta);
        $this->compileWithOpcache($dest);

        return new CompiledFile(
            $src,
            $dest,
            $namespaceInfo->getNamespace(),
        );
    }

    private function writeSourceReference(string $dest, string $phelCode): void
    {
        $sourceFile = SourceMapSiblings::sourceFile($dest);
        $this->fileIo->putContents($sourceFile, $phelCode);
    }

    private function writeSourceMap(string $dest, string $sourceMap, bool $enableSourceMaps): void
    {
        $mapFile = SourceMapSiblings::mapFile($dest);

        if ($enableSourceMaps) {
            $this->fileIo->putContents($mapFile, $sourceMap);
        } else {
            $this->fileIo->removeFile($mapFile);
        }
    }

    private function compileWithOpcache(string $filename): void
    {
        if (function_exists('opcache_compile_file')) {
            @opcache_compile_file($filename);
        }
    }
}

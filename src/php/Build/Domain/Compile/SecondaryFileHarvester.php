<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Shared\CompiledSourceHash;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use Phel\Shared\SourceMap\InlineSourceMapComments;
use Phel\Shared\SourceMap\SourceMapSiblings;
use RuntimeException;

use function count;
use function dirname;
use function file_exists;
use function is_dir;
use function mkdir;
use function preg_replace;
use function sprintf;
use function strlen;

/**
 * Writes a compiled `(in-ns ...)` secondary into the build output directory.
 *
 * Primary files compile directly through `FileCompiler`. Secondaries are pulled
 * in by the primary's `(load ...)` at build-time evaluation; that run compiles
 * each one against a warm registry. This class lands the resulting `.php` next
 * to the primary so a deployed artifact (e.g. a self-contained PHAR) ships a
 * sibling for every `(in-ns ...)` file and can `(load ...)` it without the
 * `.phel` sources or a runtime compiler.
 *
 * It never recompiles a secondary standalone — that re-runs macro expansion
 * against a partially-ready registry and fails. It takes the build-time output
 * from the compiled-code cache when enabled, else from the in-memory
 * {@see CompiledSecondaryStore} the evaluator fills during the same build. With
 * the cache off and no store a build emitted the primary `out/phel/core.php`
 * but none of its `out/phel/core/*.php` secondaries, so the bundle fataled with
 * "Cannot locate core/… for (load ...)" on first load.
 *
 * @internal
 */
final readonly class SecondaryFileHarvester
{
    public function __construct(
        private CompiledTargetPathResolver $targetPathResolver,
        private FileContentsIoInterface $fileIo,
        private CompiledSecondaryStore $compiledSecondaryStore,
        private ?CompiledCodeCacheInterface $compiledCodeCache = null,
        private bool $stripSymbolMeta = false,
        private string $cacheEnvFingerprint = '',
    ) {}

    /**
     * @param list<string> $sourceDirectories
     * @param string|null  $primaryFile       source file of the secondary's `(ns X)`
     * @param int          $optimizationLevel of the build that compiled it
     */
    public function harvest(
        NamespaceInformation $secondary,
        string $destDir,
        array $sourceDirectories,
        ?string $primaryFile = null,
        bool $enableSourceMaps = true,
        int $optimizationLevel = 0,
    ): void {
        $sourceFile = $secondary->getFile();
        $sourceCode = $this->fileIo->getContents($sourceFile);

        $phpCode = $this->compiledPhp($sourceFile, $sourceCode, $optimizationLevel);
        if ($phpCode === null) {
            // The primary never (load ...)ed this secondary during the build
            // (e.g. an orphaned file) — nothing to emit, the build still
            // succeeds.
            return;
        }

        $targetPath = $destDir . '/' . $this->targetPathResolver->resolve($secondary, $sourceDirectories, $primaryFile);
        $this->ensureDir(dirname($targetPath));
        [$phpCode, $mappings] = $this->separateSourceMap($phpCode);
        if ($this->stripSymbolMeta) {
            // Same artifact-only strip as FileCompiler: the cached/stored
            // code was evaluated with full meta during the build.
            $phpCode = SymbolMetaStripper::strip($phpCode);
            $mappings = null;
        }

        $this->fileIo->putContents($targetPath, BuiltFilePreamble::prepend($phpCode));
        if ($mappings !== null && $enableSourceMaps) {
            $this->fileIo->putContents(SourceMapSiblings::mapFile($targetPath), $mappings);
        } else {
            $this->fileIo->removeFile(SourceMapSiblings::mapFile($targetPath));
        }

        $this->fileIo->putContents(
            SourceMapSiblings::sourceFile($targetPath),
            $sourceCode,
        );
    }

    /**
     * @return array{string, string|null}
     */
    private function separateSourceMap(string $phpCode): array
    {
        // The cache writes the hash of the source behind the opening tag.
        $phpCode = (string) preg_replace('/\A<\?php[^\n]*\n/', '', $phpCode, 1);

        $parts = explode("\n", $phpCode, 3);
        if (count($parts) === 3
            && str_starts_with($parts[0], InlineSourceMapComments::FILENAME_PREFIX)
            && str_starts_with($parts[1], InlineSourceMapComments::MAPPINGS_PREFIX)
        ) {
            return [$parts[2], substr($parts[1], strlen(InlineSourceMapComments::MAPPINGS_PREFIX))];
        }

        return [$phpCode, null];
    }

    private function compiledPhp(string $sourceFile, string $sourceCode, int $optimizationLevel): ?string
    {
        if ($this->compiledCodeCache instanceof CompiledCodeCacheInterface) {
            // Must key identically to FileEvaluator's writer, or an -O>0 build
            // misses every secondary and ships a broken artifact (the #2449 mode).
            $cachedPath = $this->compiledCodeCache->get(
                $sourceFile,
                CompiledSourceHash::of($sourceCode, $optimizationLevel, $this->cacheEnvFingerprint),
            );
            if ($cachedPath !== null) {
                return $this->fileIo->getContents($cachedPath);
            }
        }

        return $this->compiledSecondaryStore->get($sourceFile);
    }

    private function ensureDir(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!file_exists($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $dir));
        }
    }
}

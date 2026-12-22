<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Shared\NamespaceInformation;
use RuntimeException;

use function dirname;
use function file_exists;
use function is_dir;
use function mkdir;
use function sprintf;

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
 * It never recompiles a secondary standalone: that re-runs macro expansion
 * against a partially-ready registry and fails. It takes what the evaluator put
 * into {@see CompiledSecondaryStore} when it ran the secondary in this build.
 *
 * @internal
 */
final readonly class SecondaryFileHarvester
{
    public function __construct(
        private CompiledTargetPathResolver $targetPathResolver,
        private FileContentsIoInterface $fileIo,
        private CompiledSecondaryStore $compiledSecondaryStore,
        private ArtifactWriter $artifactWriter,
    ) {}

    /**
     * Keeps what the evaluator runs from here on, until {@see finish()}.
     */
    public function start(): void
    {
        $this->compiledSecondaryStore->open();
    }

    public function finish(): void
    {
        $this->compiledSecondaryStore->close();
    }

    /**
     * @param list<string> $sourceDirectories
     * @param string|null  $primaryFile       source file of the secondary's `(ns X)`
     */
    public function harvest(
        NamespaceInformation $secondary,
        string $destDir,
        array $sourceDirectories,
        ?string $primaryFile = null,
        bool $enableSourceMaps = true,
    ): void {
        $sourceFile = $secondary->getFile();
        $content = $this->compiledSecondaryStore->get($sourceFile);
        if ($content === null) {
            // No `(load ...)` has pulled it in during this build.
            return;
        }

        $targetPath = $destDir . '/' . $this->targetPathResolver->resolve($secondary, $sourceDirectories, $primaryFile);
        $this->ensureDir(dirname($targetPath));
        $this->artifactWriter->write(
            new Artifact($targetPath, $this->fileIo->getContents($sourceFile), $enableSourceMaps),
            CompiledCode::fromCacheFile($content),
        );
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

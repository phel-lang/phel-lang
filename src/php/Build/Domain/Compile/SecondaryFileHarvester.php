<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceFiles;
use RuntimeException;

use function dirname;
use function file_exists;
use function is_dir;
use function mkdir;
use function sprintf;

/**
 * Writes the files that a namespace has loaded into the output directory, where
 * its built file looks for them. So a built app needs neither the sources nor
 * the compiler to `(load ...)` them.
 *
 * It never compiles one alone: that runs its macros against definitions that are
 * not all there. It takes what the evaluator put into {@see CompiledSecondaryStore}
 * when it ran the file in this build.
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
        NamespaceFiles::forgetLoads();
        $this->compiledSecondaryStore->open();
    }

    public function finish(): void
    {
        $this->compiledSecondaryStore->close();
    }

    /**
     * @param string $path see {@see NamespaceFiles::loadsOf()}
     */
    public function harvest(string $namespace, string $path, string $source, string $outputDirectory, bool $enableSourceMaps): void
    {
        $code = $this->compiledSecondaryStore->get($source);
        if ($code === null) {
            throw new RuntimeException(sprintf(
                'Cannot build %s: "%s", which it loads, stopped with an error. Fix it, or name it in "ignore-when-building" to build without it.',
                Munge::canonicalNs($namespace),
                $source,
            ));
        }

        $target = $outputDirectory . '/' . $this->targetPathResolver->resolveLoaded($namespace, $path);
        $this->ensureDir(dirname($target));
        $this->artifactWriter->write(
            new Artifact($target, $this->fileIo->getContents($source), $enableSourceMaps),
            CompiledCode::fromCacheFile($code),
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

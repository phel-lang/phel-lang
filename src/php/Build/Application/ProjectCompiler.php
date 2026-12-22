<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\BuildConfigInterface;
use Phel\Build\Domain\Compile\ArtifactSourcePath;
use Phel\Build\Domain\Compile\ArtifactSourcePaths;
use Phel\Build\Domain\Compile\ArtifactWriter;
use Phel\Build\Domain\Compile\CompiledTargetPathResolver;
use Phel\Build\Domain\Compile\FileCompilerInterface;
use Phel\Build\Domain\Compile\Output\EntryPointPhpFileInterface;
use Phel\Build\Domain\Compile\SecondaryFileHarvester;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Lang\LoadClasspath;
use Phel\Shared\BuildOptions;
use Phel\Shared\CompiledFile;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceFiles;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\OptimizationLevel;
use Phel\Shared\PathContainment;
use RuntimeException;

use function dirname;
use function getenv;
use function putenv;
use function sprintf;
use function strtolower;

/**
 * @internal
 */
final readonly class ProjectCompiler
{
    private CompiledTargetPathResolver $targetPathResolver;

    public function __construct(
        private NamespaceExtractorInterface $namespaceExtractor,
        private FileCompilerInterface $fileCompiler,
        private CompilerFacadeInterface $compilerFacade,
        private CommandFacadeInterface $commandFacade,
        private EntryPointPhpFileInterface $entryPointPhpFile,
        private BuildConfigInterface $config,
        private SecondaryFileHarvester $secondaryFileHarvester,
        private ArtifactWriter $artifactWriter,
        private DependenciesForNamespace $dependencies,
        private PathContainment $paths = new PathContainment(),
    ) {
        $this->targetPathResolver = new CompiledTargetPathResolver($compilerFacade);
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
        $namespaceInformation = $this->namespaceExtractor->getNamespacesFromDirectories($srcDirectories, failOnInvalidNsForm: true);
        $this->assertDistinctNamespaces($namespaceInformation);
        $mainNamespace = $this->config->getMainNamespace();
        if ($mainNamespace !== '') {
            // Not the other files: one can be for a library that is not installed.
            $this->dependencies->assertComplete($namespaceInformation, $srcDirectories, $mainNamespace);
        }

        $primaries = array_values(array_filter(
            $namespaceInformation,
            fn(NamespaceInformation $info): bool => $info->isPrimaryDefinition() && !$this->isIgnored($info->getFile()),
        ));
        $sourcePaths = $this->artifactSourcePaths($primaries, $dest);
        $this->ensureDirectory($dest);
        $previousSources = ArtifactSourcePath::setOriginalSources($sourcePaths->originalSources());
        $this->artifactWriter->start($sourcePaths);
        $this->secondaryFileHarvester->start();
        try {
            /** @var list<CompiledFile> $result */
            $result = [];
            foreach ($primaries as $info) {
                $targetFile = $dest . '/' . $this->targetPathResolver->resolve($info->getNamespace());
                $this->ensureDirectory(dirname($targetFile));
                $result[] = $this->fileCompiler->compileFile(
                    $info->getFile(),
                    $targetFile,
                    $buildOptions->isSourceMapEnabled(),
                    $optimizationLevel,
                    $buildOptions->isCacheEnabled() && !$this->isAlwaysCompiled($targetFile),
                );
            }

            foreach ($primaries as $info) {
                foreach ($this->loadedFiles($info->getNamespace()) as $path => $file) {
                    $this->secondaryFileHarvester->harvest($info->getNamespace(), $path, $file, $dest, $buildOptions->isSourceMapEnabled());
                }
            }

            $this->artifactWriter->removeWhatTheLastBuildLeft($dest);

            if ($this->config->shouldCreateEntryPointPhpFile()) {
                $this->entryPointPhpFile->createFile();
            }

            return $result;
        } finally {
            $this->secondaryFileHarvester->finish();
            $this->artifactWriter->finish();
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
            if ($this->isIgnored($info->getFile())) {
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
     * The files that a namespace has taken in with `(load ...)` while it ran in
     * this build. They run then and not by themselves: their macros need what
     * the namespace has defined so far.
     *
     * @return array<string, string> see {@see NamespaceFiles::loadsOf()}
     */
    private function loadedFiles(string $namespace): array
    {
        return array_filter(NamespaceFiles::loadsOf($namespace), fn(string $file): bool => !$this->isIgnored($file));
    }

    /**
     * @param list<NamespaceInformation> $primaries
     */
    private function artifactSourcePaths(array $primaries, string $dest): ArtifactSourcePaths
    {
        $compiled = [];
        foreach ($primaries as $info) {
            $compiled[$info->getFile()] = $dest . '/' . $this->targetPathResolver->resolve($info->getNamespace());
        }

        return new ArtifactSourcePaths($compiled, function () use ($primaries, $dest): array {
            $loaded = [];
            foreach ($primaries as $info) {
                foreach ($this->loadedFiles($info->getNamespace()) as $path => $file) {
                    $loaded[$file] = $dest . '/' . $this->targetPathResolver->resolveLoaded($info->getNamespace(), $path);
                }
            }

            return $loaded;
        });
    }

    private function isIgnored(string $file): bool
    {
        return array_any($this->config->getPathsToIgnore(), fn(string $path): bool => $this->paths->contains($file, $path));
    }

    private function isAlwaysCompiled(string $targetFile): bool
    {
        return array_any($this->config->getPathsToAvoidCache(), fn(string $path): bool => $this->paths->contains($targetFile, $path));
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $directory));
        }
    }
}

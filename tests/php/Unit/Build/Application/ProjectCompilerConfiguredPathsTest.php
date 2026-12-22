<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Override;
use Phel\Build\Application\BundledNamespaceIndex;
use Phel\Build\Application\DependenciesForNamespace;
use Phel\Build\Application\LooseFiles;
use Phel\Build\Application\MissingRequireReporter;
use Phel\Build\Application\NamedFileError;
use Phel\Build\Application\ProjectCompiler;
use Phel\Build\BuildConfigInterface;
use Phel\Build\Domain\Compile\ArtifactWriter;
use Phel\Build\Domain\Compile\CompiledSecondaryStore;
use Phel\Build\Domain\Compile\CompiledTargetPathResolver;
use Phel\Build\Domain\Compile\FileCompilerInterface;
use Phel\Build\Domain\Compile\Output\EntryPointPhpFileInterface;
use Phel\Build\Domain\Compile\SecondaryFileHarvester;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Shared\BuildOptions;
use Phel\Shared\CompiledFile;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\PathContainment;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function basename;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/**
 * `ignore-when-building` and `no-cache-when-building` name files with `/`,
 * while a scanned path has `\` on Windows. The entries here are written the
 * other way around, which needs the same rule and runs on every system. The
 * namespaces have one segment, so no path here holds a separator of the system.
 */
final class ProjectCompilerConfiguredPathsTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    #[Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phel-configured-' . uniqid();
        mkdir($this->dir . '/src', 0o755, true);
        foreach (['main', 'scratch'] as $name) {
            file_put_contents($this->dir . '/src/' . $name . '.phel', '(ns ' . $name . ')');
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    #[DataProvider('ignoredPaths')]
    public function test_an_ignored_file_is_not_built(bool $windows, string $entry, array $built): void
    {
        $files = $this->compiler($windows, ignore: [$entry])->compileProject(new BuildOptions(enableCache: true, enableSourceMap: false));

        self::assertSame($built, array_map(static fn(CompiledFile $file): string => basename($file->getSourceFile()), $files));
    }

    public static function ignoredPaths(): iterable
    {
        yield 'with the separator of the scan' => [false, 'src/scratch.phel', ['main.phel']];
        yield 'with the other separator on Windows' => [true, 'src\\scratch.phel', ['main.phel']];
        yield 'with a backslash elsewhere, part of a name' => [false, 'src\\scratch.phel', ['main.phel', 'scratch.phel']];
    }

    #[DataProvider('uncachedPaths')]
    public function test_a_file_without_cache_is_compiled_each_time(bool $windows, string $entry, bool $isFromCache): void
    {
        $compiler = $this->compiler($windows, ignore: ['src/scratch.phel'], uncached: [$entry]);
        $options = new BuildOptions(enableCache: true, enableSourceMap: false);

        self::assertSame($isFromCache, $compiler->compileProject($options)[0]->isCached());
    }

    public static function uncachedPaths(): iterable
    {
        yield 'no entry matches' => [false, 'out/other.php', true];
        yield 'with the separator of the target' => [false, 'out/main.php', false];
        yield 'with the other separator on Windows' => [true, 'out\\main.php', false];
        yield 'with a backslash elsewhere, part of a name' => [false, 'out\\main.php', true];
    }

    /**
     * @param list<string> $ignore
     * @param list<string> $uncached
     */
    private function compiler(bool $windows, array $ignore, array $uncached = []): ProjectCompiler
    {
        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespacesFromDirectories')->willReturn(array_map(
            fn(string $name): NamespaceInformation => new NamespaceInformation($this->dir . '/src/' . $name . '.phel', $name, []),
            ['main', 'scratch'],
        ));

        $commandFacade = $this->createStub(CommandFacadeInterface::class);
        $commandFacade->method('getSourceDirectories')->willReturn([$this->dir . '/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn([]);
        $commandFacade->method('getOutputDirectory')->willReturn($this->dir . '/out');

        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('encodeNs')->willReturnArgument(0);

        $config = $this->createStub(BuildConfigInterface::class);
        $config->method('getPathsToIgnore')->willReturn($ignore);
        $config->method('getPathsToAvoidCache')->willReturn($uncached);

        $fileCompiler = $this->createStub(FileCompilerInterface::class);
        $fileCompiler->method('compileFile')->willReturnCallback(
            static fn(string $source, string $target, bool $maps, ?int $level, bool $enableCache): CompiledFile => new CompiledFile($source, $target, 'main', $enableCache),
        );

        $fileIo = new SystemFileIo();
        $writer = new ArtifactWriter($fileIo);
        $namedFileError = new NamedFileError($namespaceExtractor);

        return new ProjectCompiler(
            $namespaceExtractor,
            $fileCompiler,
            $compilerFacade,
            $commandFacade,
            $this->createStub(EntryPointPhpFileInterface::class),
            $config,
            new SecondaryFileHarvester(new CompiledTargetPathResolver($compilerFacade), $fileIo, new CompiledSecondaryStore(), $writer),
            $writer,
            new DependenciesForNamespace(
                $namespaceExtractor,
                new BundledNamespaceIndex($namespaceExtractor, $commandFacade, $compilerFacade),
                new MissingRequireReporter($compilerFacade, $namedFileError),
                $commandFacade,
                new LooseFiles($namespaceExtractor),
                $namedFileError,
            ),
            new PathContainment($windows),
        );
    }
}

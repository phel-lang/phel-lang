<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel\Build\Application\FileCompiler;
use Phel\Build\Application\LoadedSources;
use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\Compile\ArtifactWriter;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Shared\CompileOptions;
use Phel\Shared\EmitterResult;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class FileCompilerTest extends TestCase
{
    use RemoveDirTrait;

    private ?CompileOptions $capturedOptions = null;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-file-compiler-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_compile_file_defaults_to_optimization_level_zero(): void
    {
        $compiler = new FileCompiler(
            $this->createCapturingCompilerFacade(),
            $this->createNamespaceExtractor(),
            $this->createStub(FileContentsIoInterface::class),
            new LoadedSources('test'),
            new ArtifactWriter(new SystemFileIo()),
            static fn(): ?CompiledCodeCacheInterface => null,
        );

        $compiler->compileFile('/src/test.phel', $this->directory . '/test.php', false);

        self::assertNotNull($this->capturedOptions);
        self::assertSame(0, $this->capturedOptions->getOptimizationLevel());
    }

    public function test_compile_file_uses_constructor_optimization_level(): void
    {
        $compiler = new FileCompiler(
            $this->createCapturingCompilerFacade(),
            $this->createNamespaceExtractor(),
            $this->createStub(FileContentsIoInterface::class),
            new LoadedSources('test'),
            new ArtifactWriter(new SystemFileIo()),
            static fn(): ?CompiledCodeCacheInterface => null,
            defaultOptimizationLevel: 2,
        );

        $compiler->compileFile('/src/test.phel', $this->directory . '/test.php', false);

        self::assertNotNull($this->capturedOptions);
        self::assertSame(2, $this->capturedOptions->getOptimizationLevel());
    }

    public function test_explicit_optimization_level_overrides_constructor_default(): void
    {
        $compiler = new FileCompiler(
            $this->createCapturingCompilerFacade(),
            $this->createNamespaceExtractor(),
            $this->createStub(FileContentsIoInterface::class),
            new LoadedSources('test'),
            new ArtifactWriter(new SystemFileIo()),
            static fn(): ?CompiledCodeCacheInterface => null,
            defaultOptimizationLevel: 2,
        );

        $compiler->compileFile('/src/test.phel', $this->directory . '/test.php', false, 0);

        self::assertNotNull($this->capturedOptions);
        self::assertSame(0, $this->capturedOptions->getOptimizationLevel());
    }

    private function createCapturingCompilerFacade(): CompilerFacadeInterface
    {
        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('compile')
            ->willReturnCallback(function (string $code, CompileOptions $options): EmitterResult {
                $this->capturedOptions = $options;

                return new EmitterResult(false, '$compiled = true;', '', '');
            });

        return $compilerFacade;
    }

    private function createNamespaceExtractor(): NamespaceExtractorInterface
    {
        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation('/src/test.phel', 'test\\ns', ['phel.core']),
        );

        return $namespaceExtractor;
    }
}

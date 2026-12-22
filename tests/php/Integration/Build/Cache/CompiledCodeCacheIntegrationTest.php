<?php

declare(strict_types=1);

namespace PhelTest\Integration\Build\Cache;

use Phel;
use Phel\Build\Application\FileEvaluator;
use Phel\Build\Application\LoadedSources;
use Phel\Build\BuildFacade;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Infrastructure\Cache\CompiledCodeCache;
use Phel\Command\Infrastructure\SourceMapExtractor;
use Phel\Compiler\CompilerFacade;
use Phel\Lang\LoadClasspath;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function dirname;

final class CompiledCodeCacheIntegrationTest extends TestCase
{
    use RemoveDirTrait;

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phel-cache-integration-' . uniqid();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->cacheDir);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_cached_sibling_load_survives_removing_a_directory_alias(): void
    {
        $root = dirname(__DIR__, 5);
        Phel::bootstrap($root);
        $compiler = new CompilerFacade();
        $compiler->initializeNewGlobalEnvironment();
        LoadClasspath::publish([$root . '/src/phel']);
        new BuildFacade()->evalFile($root . '/src/phel/core.phel');
        LoadClasspath::publish([]);

        $sourceDir = $this->cacheDir . '/real';
        mkdir($sourceDir, 0o700, true);
        $main = $sourceDir . '/main.phel';
        file_put_contents($main, "(ns cache-alias.main)\n(load \"child\")\n");
        file_put_contents($sourceDir . '/child.phel', '(in-ns cache-alias.main) (def answer 42)');
        $alias = $this->cacheDir . '/alias';
        if (!@symlink($sourceDir, $alias)) {
            self::markTestSkipped('Directory symlinks are unavailable.');
        }

        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespaceFromFile')->willReturn(new NamespaceInformation($main, 'cache-alias.main', []));
        $cache = new CompiledCodeCache($this->cacheDir . '/cache');
        $evaluator = new FileEvaluator($compiler, $extractor, new LoadedSources('test'), $cache);

        try {
            $cold = $evaluator->evalFile($alias . '/main.phel');
            touch($cold->getTargetFile(), 1);
            $this->removeDirectoryLink($alias);

            $warm = $evaluator->evalFile($main);

            self::assertSame($cold->getTargetFile(), $warm->getTargetFile());
            clearstatcache();
            self::assertSame(1, filemtime($warm->getTargetFile()));
            self::assertSame(42, Phel::getDefinition('cache_alias.main', 'answer'));
            self::assertSame(realpath($main), new SourceMapExtractor()->extractFromFile($warm->getTargetFile())->filename());
        } finally {
            $this->removeDirectoryLink($alias);
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_a_secondary_cache_miss_resolves_a_reloaded_primary_declaration(): void
    {
        $root = dirname(__DIR__, 5);
        Phel::bootstrap($root);
        $compiler = new CompilerFacade();
        $compiler->initializeNewGlobalEnvironment();
        LoadClasspath::publish([$root . '/src/phel']);
        new BuildFacade()->evalFile($root . '/src/phel/core.phel');

        mkdir($this->cacheDir, 0o700, true);
        $primary = $compiler->compile('(in-ns cache-forward.main) (declare later)');
        $primaryFile = $this->cacheDir . '/primary.php';
        file_put_contents($primaryFile, "<?php\n" . $primary->getPhpCode());
        $compiler->initializeNewGlobalEnvironment();
        require $primaryFile;

        $secondary = $this->cacheDir . '/secondary.phel';
        file_put_contents($secondary, '(in-ns cache-forward.main) (def read-later (fn [] later))');
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespaceFromFile')->willReturn(new NamespaceInformation($secondary, 'cache-forward.main', []));
        $evaluator = new FileEvaluator($compiler, $extractor, new LoadedSources('test'), new CompiledCodeCache($this->cacheDir . '/cache'));

        $compiled = $evaluator->evalFile($secondary);

        self::assertFileExists($compiled->getTargetFile());
        self::assertNull(Phel::getDefinition('cache_forward.main', 'read-later')());
    }

    private function removeDirectoryLink(string $path): void
    {
        if (!is_link($path)) {
            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            rmdir($path);
            return;
        }

        unlink($path);
    }

}

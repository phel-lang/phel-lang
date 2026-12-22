<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Iterator;
use Phel;
use Phel\Build\Application\FileEvaluator;
use Phel\Build\Application\LoadedSources;
use Phel\Build\BuildFacade;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Infrastructure\Cache\CompiledCodeCache;
use Phel\Lang\Registry;
use Phel\Shared\CompileOptions;
use Phel\Shared\EmitterResult;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function file_get_contents;
use function file_put_contents;
use function sprintf;
use function strlen;

use const FILE_APPEND;

final class FileEvaluatorTest extends TestCase
{
    use RemoveDirTrait;

    private string $tempDir;

    /** @var array<string, mixed> */
    private array $definitionsOfOtherTests = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phel-test-' . uniqid();
        mkdir($this->tempDir, 0755, true);
        FileEvaluator::resetState();
        $this->definitionsOfOtherTests = Registry::getInstance()->snapshot();
        Phel::clear();
    }

    protected function tearDown(): void
    {
        $this->removeDirNowAndAtShutdown($this->tempDir);
        FileEvaluator::resetState();
        Registry::getInstance()->restore($this->definitionsOfOtherTests);
    }

    public function test_eval_file_uses_cache_on_hit(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, '$result = 42;');

        // Compiler should NOT be called when cache hits
        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->never())->method('compileForCache');
        $compilerFacade->expects($this->never())->method('eval');

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($sourceFile, $result->getSourceFile());
        self::assertSame($namespace, $result->getNamespace());
        self::assertStringContainsString('test_namespace__', $result->getTargetFile());
        self::assertStringEndsWith('.php', $result->getTargetFile());
    }

    public function test_eval_file_uses_precompiled_sibling_when_present(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        $namespace = 'test\\namespace';

        // A precompiled `.php` sibling carrying the build preamble must be
        // required directly, bypassing the cache and the compiler entirely.
        $siblingFile = $this->tempDir . '/test.php';
        file_put_contents(
            $siblingFile,
            BuiltFilePreamble::prepend("\$GLOBALS['phel_precompiled_sibling_ran'] = true;\n"),
        );

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())->method('initializeGlobalEnvironment');
        $compilerFacade->expects($this->never())->method('compileForCache');
        $compilerFacade->expects($this->never())->method('eval');

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($sourceFile, $result->getSourceFile());
        self::assertSame($siblingFile, $result->getTargetFile());
        self::assertSame($namespace, $result->getNamespace());
        self::assertTrue($GLOBALS['phel_precompiled_sibling_ran'] ?? false);

        unset($GLOBALS['phel_precompiled_sibling_ran']);
    }

    public function test_re_eval_of_precompiled_sibling_keeps_forward_declared_def(): void
    {
        // #2673: a bundled primary forward-declares a def as null, then a
        // `require_once` secondary registers the real value. A second evalFile
        // must not re-run the primary and re-null the def (`map`/`seq`/`nil?`
        // in phel.core). This is the exact shape only the PHAR ships.
        $namespace = 'test\\precompiled_idempotent_2673';
        $defName = 'the-fn';

        $sourceFile = $this->tempDir . '/core.phel';
        file_put_contents($sourceFile, '(ns test\\precompiled_idempotent_2673)');

        // The secondary is pulled in with `require_once`, so it runs once per
        // process — mirroring a compiled `(load ...)` secondary.
        $this->writePrecompiledDef(
            $this->tempDir . '/core-secondary.php',
            $namespace,
            $defName,
            "static fn () => 'real'",
        );

        $this->writePrecompiledDef(
            $this->tempDir . '/core.php',
            $namespace,
            $defName,
            'null',
            "require_once __DIR__ . '/core-secondary.php';\n",
        );

        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor);
        $evaluator->evalFile($sourceFile);
        $evaluator->evalFile($sourceFile);

        $def = Registry::getInstance()->getDefinition($namespace, $defName);
        self::assertNotNull($def, 'Re-evaluating a precompiled sibling must not null a forward-declared def');
        self::assertSame('real', $def());

        Registry::getInstance()->removeNamespace($namespace);
    }

    public function test_eval_file_ignores_precompiled_sibling_during_build(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        $namespace = 'test\\namespace';

        // A precompiled sibling exists, but `phel build` must compile the
        // source (and harvest its secondaries) rather than short-circuit to
        // the bundled artifact.
        file_put_contents(
            $this->tempDir . '/test.php',
            BuiltFilePreamble::prepend("\$GLOBALS['phel_build_sibling_ran'] = true;\n"),
        );

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$compiled = true;', '', ''));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $cache = new CompiledCodeCache($this->tempDir . '/cache');
        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);

        BuildFacade::enableBuildMode();
        try {
            $evaluator->evalFile($sourceFile);
        } finally {
            BuildFacade::disableBuildMode();
        }

        self::assertArrayNotHasKey('phel_build_sibling_ran', $GLOBALS);
    }

    public function test_eval_file_ignores_non_phel_php_sibling(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $namespace = 'test\\namespace';

        // A hand-written PHP file next to a Phel source (no build preamble)
        // must NOT be treated as a precompiled artifact.
        file_put_contents($this->tempDir . '/test.php', "<?php\nthrow new \\RuntimeException('must not run');\n");

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())->method('eval');

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($namespace, $result->getNamespace());
        self::assertSame('', $result->getTargetFile());
    }

    #[DataProvider('outdatedPreambles')]
    public function test_eval_file_recompiles_source_instead_of_loading_an_outdated_sibling(string $preamble): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        file_put_contents($this->tempDir . '/test.php', $preamble . "throw new \\RuntimeException('outdated sibling must not run');\n");

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$compiled = true;', '', ''));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, 'test\\namespace', ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, new CompiledCodeCache($this->tempDir . '/cache'));
        $result = $evaluator->evalFile($sourceFile);

        self::assertNotSame($this->tempDir . '/test.php', $result->getTargetFile());
        self::assertSame('test\\namespace', $result->getNamespace());
    }

    public static function outdatedPreambles(): Iterator
    {
        yield 'older runtime' => ["<?php declare(strict_types=1); // Built with Phel v0.0.0\n"];
        yield 'unstamped legacy build' => ["<?php declare(strict_types=1);\n"];
    }

    public function test_eval_file_compiles_on_cache_miss(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        $cache = new CompiledCodeCache($cacheDir);

        // Compiler should be called when cache misses
        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$compiled = true;', '', ''));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($sourceFile, $result->getSourceFile());
        self::assertSame($namespace, $result->getNamespace());
    }

    public function test_eval_file_stores_result_in_cache_after_compilation(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';
        $compiledCode = '$result = 123;';

        $cache = new CompiledCodeCache($cacheDir);

        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('compileForCache')
            ->willReturn(new EmitterResult(false, $compiledCode, '', ''));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $evaluator->evalFile($sourceFile);

        $cachedPath = $cache->getCompiledPath($sourceFile, $namespace);
        self::assertFileExists($cachedPath);
        self::assertStringContainsString($compiledCode, (string) file_get_contents($cachedPath));
    }

    /**
     * A deprecation is found while a namespace compiles, and a warm cache
     * used to serve the namespace without ever mentioning it again (#3222).
     * The compile's notices are stored with the entry and replayed on a hit.
     */
    public function test_eval_file_stores_the_deprecations_the_compile_found(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $namespace = 'test\\namespace';
        $records = [['message' => 'php/new is deprecated', 'announced' => false]];

        $cache = new CompiledCodeCache($this->tempDir . '/cache');

        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$result = 1;', '', '', $records));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $this->evaluator($compilerFacade, $namespaceExtractor, $cache)->evalFile($sourceFile);

        self::assertSame($records, $this->storedEntry($cache, $sourceFile, $namespace)?->deprecations);
    }

    public function test_eval_file_replays_the_deprecations_stored_with_a_cache_hit(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $namespace = 'test\\namespace';
        $records = [['message' => 'php/new is deprecated', 'announced' => false]];

        $cache = new CompiledCodeCache($this->tempDir . '/cache');
        $this->storeCompiled($cache, $sourceFile, $namespace, '$result = 42;', deprecations: $records);

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->never())->method('compileForCache');
        $compilerFacade->expects($this->once())->method('replayDeprecations')->with($records);

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $this->evaluator($compilerFacade, $namespaceExtractor, $cache)->evalFile($sourceFile);
    }

    public function test_eval_file_caches_code_with_inline_source_map(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        $cache = new CompiledCodeCache($cacheDir);

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects(self::once())
            ->method('compileForCache')
            ->with($sourceCode, self::callback(
                static fn(CompileOptions $options): bool => $options->isSourceMapsEnabled(),
            ))
            ->willReturn(new EmitterResult(true, '$result = 123;', 'AAAA', $sourceFile));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $evaluator->evalFile($sourceFile);

        $cachedPath = $cache->getCompiledPath($sourceFile, $namespace);
        $cachedCode = (string) file_get_contents($cachedPath);
        self::assertStringContainsString('// ' . $sourceFile, $cachedCode);
        self::assertStringContainsString('// ;;AAAA', $cachedCode);
    }

    public function test_eval_file_without_cache_compiles_directly(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        $namespace = 'test\\namespace';

        // No cache provided
        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())->method('eval');
        $compilerFacade->expects($this->never())->method('compileForCache');

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($sourceFile, $result->getSourceFile());
        self::assertSame($namespace, $result->getNamespace());
        self::assertSame('', $result->getTargetFile());
    }

    public function test_eval_file_recompiles_when_source_hash_changes(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';
        $oldCode = '(ns test\\namespace)';
        $newCode = '(ns test\\namespace) (def x 1)';

        file_put_contents($sourceFile, $oldCode);
        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, '$old = true;');

        file_put_contents($sourceFile, $newCode);

        // Compiler should be called because hash changed
        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$new = true;', '', ''));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($sourceFile, $result->getSourceFile());
    }

    public function test_same_size_rewrite_with_preserved_mtime_still_recompiles(): void
    {
        $sourceFile = $this->tempDir . '/same-size.phel';
        $namespace = 'test.namespace';
        $oldCode = '(ns test.namespace) (def x 1)';
        $newCode = '(ns test.namespace) (def x 2)';
        $mtime = time() - 60;
        file_put_contents($sourceFile, $oldCode);
        touch($sourceFile, $mtime);
        $cache = new CompiledCodeCache($this->tempDir . '/cache');
        $this->storeCompiled($cache, $sourceFile, $namespace, '$old = true;');

        file_put_contents($sourceFile, $newCode);
        touch($sourceFile, $mtime);
        clearstatcache(true, $sourceFile);
        self::assertSame(strlen($oldCode), filesize($sourceFile));
        self::assertSame($mtime, filemtime($sourceFile));

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$new = true;', '', ''));
        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(new NamespaceInformation($sourceFile, $namespace, []));

        $this->evaluator($compilerFacade, $namespaceExtractor, $cache)->evalFile($sourceFile);
    }

    public function test_eval_file_recovers_from_corrupt_cache(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        // The first line is right and the rest is damaged.
        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, '$result = 1;');
        file_put_contents($cache->getCompiledPath($sourceFile, $namespace), ' {{{', FILE_APPEND);

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$result = 42;', '', ''));

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($namespace, $result->getNamespace());
    }

    public function test_eval_file_propagates_user_code_exceptions(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        // Put code that throws a user exception in cache
        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, 'throw new \\RuntimeException("User code error");');

        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('User code error');

        $evaluator->evalFile($sourceFile);
    }

    public function test_cache_hit_with_env_data_restores_environment(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        $envData = [
            'refers' => ['map' => ['ns' => null, 'name' => 'phel.core']],
            'require_aliases' => [],
            'use_aliases' => [],
        ];
        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, '$result = 1;', $envData);

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())->method('initializeGlobalEnvironment');
        $compilerFacade->expects($this->once())
            ->method('restoreNamespaceEnvironmentData')
            ->with($namespace, $envData);

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $result = $evaluator->evalFile($sourceFile);

        self::assertSame($namespace, $result->getNamespace());
    }

    public function test_cache_miss_stores_environment_data(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        $cache = new CompiledCodeCache($cacheDir);
        $envData = [
            'refers' => [],
            'require_aliases' => ['str' => ['ns' => null, 'name' => 'phel\\string']],
            'use_aliases' => [],
        ];

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$compiled = true;', '', ''));
        $compilerFacade->expects($this->once())
            ->method('getNamespaceEnvironmentData')
            ->with($namespace)
            ->willReturn($envData);

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $evaluator->evalFile($sourceFile);

        self::assertSame($envData, $this->storedEntry($cache, $sourceFile, $namespace)?->environment);
    }

    public function test_restore_environment_skipped_on_second_call_for_same_namespace(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, '$result = 1;', [
            'refers' => ['map' => ['ns' => null, 'name' => 'phel.core']],
            'require_aliases' => [],
            'use_aliases' => [],
        ]);

        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->exactly(2))->method('initializeGlobalEnvironment');
        $compilerFacade->expects($this->once())->method('restoreNamespaceEnvironmentData');

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache);
        $evaluator->evalFile($sourceFile);
        $evaluator->evalFile($sourceFile);
    }

    public function test_eval_file_passes_optimization_level_to_compiler(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        file_put_contents($sourceFile, '(ns test\\namespace)');
        $namespace = 'test\\namespace';

        $capturedOptions = null;
        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('eval')
            ->willReturnCallback(static function (string $code, CompileOptions $options) use (&$capturedOptions): mixed {
                $capturedOptions = $options;

                return null;
            });

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, level: 2);
        $evaluator->evalFile($sourceFile);

        self::assertInstanceOf(CompileOptions::class, $capturedOptions);
        self::assertSame(2, $capturedOptions->getOptimizationLevel());
    }

    public function test_changing_optimization_level_invalidates_cached_code(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $cacheDir = $this->tempDir . '/cache';
        $namespace = 'test\\namespace';

        // Entry stored under the plain level-0 hash must not satisfy a level-2 run.
        $cache = new CompiledCodeCache($cacheDir);
        $this->storeCompiled($cache, $sourceFile, $namespace, '$level0 = true;');

        $capturedOptions = null;
        $compilerFacade = $this->createMock(CompilerFacadeInterface::class);
        $compilerFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturnCallback(static function (string $code, CompileOptions $options) use (&$capturedOptions): EmitterResult {
                $capturedOptions = $options;

                return new EmitterResult(false, '$level2 = true;', '', '');
            });

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $evaluator = $this->evaluator($compilerFacade, $namespaceExtractor, $cache, level: 2);
        $evaluator->evalFile($sourceFile);

        self::assertInstanceOf(CompileOptions::class, $capturedOptions);
        self::assertSame(2, $capturedOptions->getOptimizationLevel());

        // A second level-2 run must hit the freshly stored level-2 entry.
        FileEvaluator::resetState();
        $secondFacade = $this->createMock(CompilerFacadeInterface::class);
        $secondFacade->expects($this->never())->method('compileForCache');
        $secondFacade->expects($this->never())->method('eval');

        $secondEvaluator = $this->evaluator($secondFacade, $namespaceExtractor, $cache, level: 2);
        $result = $secondEvaluator->evalFile($sourceFile);

        self::assertSame($namespace, $result->getNamespace());
    }

    public function test_changing_the_declared_env_fingerprint_invalidates_cached_code(): void
    {
        $sourceFile = $this->tempDir . '/test.phel';
        $sourceCode = '(ns test\\namespace)';
        file_put_contents($sourceFile, $sourceCode);
        $namespace = 'test\\namespace';

        $namespaceExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $namespaceExtractor->method('getNamespaceFromFile')->willReturn(
            new NamespaceInformation($sourceFile, $namespace, ['phel.core']),
        );

        $cache = new CompiledCodeCache($this->tempDir . '/cache');

        // First run: the macros expanded under whatever `MY_MODE=a` meant.
        $firstFacade = $this->createMock(CompilerFacadeInterface::class);
        $firstFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$modeA = true;', '', ''));

        $this->evaluator($firstFacade, $namespaceExtractor, $cache, environment: 'fingerprint-a')->evalFile($sourceFile);

        // Same source, another value behind the same macros: the entry the
        // first run wrote must not satisfy this one (#3236).
        FileEvaluator::resetState();
        $secondFacade = $this->createMock(CompilerFacadeInterface::class);
        $secondFacade->expects($this->once())
            ->method('compileForCache')
            ->willReturn(new EmitterResult(false, '$modeB = true;', '', ''));

        $this->evaluator($secondFacade, $namespaceExtractor, $cache, environment: 'fingerprint-b')->evalFile($sourceFile);

        // A repeat under the same value is served from the cache again.
        FileEvaluator::resetState();
        $thirdFacade = $this->createMock(CompilerFacadeInterface::class);
        $thirdFacade->expects($this->never())->method('compileForCache');
        $thirdFacade->expects($this->never())->method('eval');

        $result = $this->evaluator($thirdFacade, $namespaceExtractor, $cache, environment: 'fingerprint-b')->evalFile($sourceFile);

        self::assertSame($namespace, $result->getNamespace());
    }

    private function evaluator(
        CompilerFacadeInterface $compilerFacade,
        NamespaceExtractorInterface $namespaceExtractor,
        ?CompiledCodeCache $cache = null,
        int $level = 0,
        string $environment = '',
    ): FileEvaluator {
        return new FileEvaluator($compilerFacade, $namespaceExtractor, new LoadedSources('test', $environment), $cache, $level);
    }

    /**
     * As an earlier run left it.
     *
     * @param array<string, mixed>                          $environment
     * @param list<array{message: string, announced: bool}> $deprecations
     */
    private function storeCompiled(
        CompiledCodeCache $cache,
        string $sourceFile,
        string $namespace,
        string $phpCode,
        array $environment = ['refers' => [], 'require_aliases' => [], 'use_aliases' => []],
        array $deprecations = [],
    ): void {
        $entry = new CompiledEntry($this->keyOf($sourceFile, $namespace), [], [], [], $environment, $deprecations);
        $cache->put($sourceFile, $namespace, $entry, $phpCode);
    }

    private function storedEntry(CompiledCodeCache $cache, string $sourceFile, string $namespace): ?CompiledEntry
    {
        return $cache->find($sourceFile, $namespace, $this->keyOf($sourceFile, $namespace));
    }

    private function keyOf(string $sourceFile, string $namespace): string
    {
        $sources = new LoadedSources('test');
        $info = new NamespaceInformation($sourceFile, $namespace, ['phel.core']);

        return (string) $sources->key($sources->start($info, $sourceFile, (string) file_get_contents($sourceFile), 0));
    }

    /**
     * Writes a precompiled `.php` sibling that registers one def via
     * `\Phel::addDefinition`, mirroring the shape the PHAR bundles.
     */
    private function writePrecompiledDef(
        string $path,
        string $namespace,
        string $defName,
        string $valueExpr,
        string $trailer = '',
    ): void {
        file_put_contents(
            $path,
            BuiltFilePreamble::prepend(sprintf(
                "%s::addDefinition(%s, %s, %s);\n",
                '\\' . Phel::class,
                var_export($namespace, true),
                var_export($defName, true),
                $valueExpr,
            ) . $trailer),
        );
    }

}

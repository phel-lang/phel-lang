<?php

declare(strict_types=1);

namespace Phel\Api;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Api\Application\Analysis\LexAndParseStage;
use Phel\Api\Application\Analysis\PreloadDependenciesStage;
use Phel\Api\Application\Analysis\ReadAndAnalyzeStage;
use Phel\Api\Application\CompletionDocFormatter;
use Phel\Api\Application\CompletionDocResolver;
use Phel\Api\Application\DaemonSourceAnalyzer;
use Phel\Api\Application\DocViewFormatter;
use Phel\Api\Application\FormReader;
use Phel\Api\Application\FunctionDocSearch;
use Phel\Api\Application\LibraryFunctionFinder;
use Phel\Api\Application\LocalBindingResolver;
use Phel\Api\Application\NameReader;
use Phel\Api\Application\PhelFnGroupKeyGenerator;
use Phel\Api\Application\PhelFnNormalizer;
use Phel\Api\Application\PhelSignatureResolver;
use Phel\Api\Application\PhpInteropCompleter;
use Phel\Api\Application\PhpInteropDocResolver;
use Phel\Api\Application\PointCompleter;
use Phel\Api\Application\ProjectIndexer;
use Phel\Api\Application\ReferenceFinder;
use Phel\Api\Application\ReplCompleter;
use Phel\Api\Application\SourceAnalyzer;
use Phel\Api\Application\SymbolAtPoint;
use Phel\Api\Application\SymbolExtractor;
use Phel\Api\Application\SymbolMetadataFinder;
use Phel\Api\Application\SymbolResolver;
use Phel\Api\Domain\PhelFnGroupKeyGeneratorInterface;
use Phel\Api\Domain\PhelFnLoaderInterface;
use Phel\Api\Domain\PhelFnNormalizerInterface;
use Phel\Api\Domain\PointCompleterInterface;
use Phel\Api\Domain\ProjectIndexerInterface;
use Phel\Api\Domain\ReferenceFinderInterface;
use Phel\Api\Domain\ReplCompleterInterface;
use Phel\Api\Domain\SourceAnalyzerInterface;
use Phel\Api\Domain\SymbolMetadataFinderInterface;
use Phel\Api\Domain\SymbolResolverInterface;
use Phel\Api\Infrastructure\Daemon\ApiDaemon;
use Phel\Api\Infrastructure\NativeSymbolCatalog;
use Phel\Api\Infrastructure\PhelFnLoader;
use Phel\Api\Infrastructure\PhelFunctionRuntimeLoader;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Munge;

use function dirname;

/**
 * @extends AbstractFactory<ApiConfig>
 *
 * @internal
 */
#[ServiceMap(method: 'getConfig', className: ApiConfig::class)]
final class ApiFactory extends AbstractFactory
{
    public function createReplCompleter(): ReplCompleterInterface
    {
        return new ReplCompleter(
            $this->createPhelFnLoader(),
            $this->getConfig()->allNamespaces(),
            $this->getCompilerFacade()->getGlobalEnvironment(),
            nativeSymbolNames: array_keys(NativeSymbolCatalog::definitions()),
        );
    }

    public function createCompletionDocResolver(): CompletionDocResolver
    {
        return new CompletionDocResolver(
            $this->createSymbolMetadataFinder(),
            new CompletionDocFormatter(),
        );
    }

    public function createDocViewFormatter(): DocViewFormatter
    {
        return new DocViewFormatter();
    }

    public function createFunctionDocSearch(): FunctionDocSearch
    {
        return new FunctionDocSearch();
    }

    public function createPhelFnNormalizer(): PhelFnNormalizerInterface
    {
        return new PhelFnNormalizer(
            $this->createPhelFnLoader(),
            $this->createPhelFnGroupKeyGenerator(),
            $this->getConfig()->allNamespaces(),
            $this->getConfig()->githubRef(),
        );
    }

    public function createDaemonSourceAnalyzer(): SourceAnalyzerInterface
    {
        return $this->singleton(
            DaemonSourceAnalyzer::class,
            fn(): DaemonSourceAnalyzer => new DaemonSourceAnalyzer($this->createSourceAnalyzer(), $this->getRunFacade()),
        );
    }

    public function createSourceAnalyzer(): SourceAnalyzerInterface
    {
        $compilerFacade = $this->getCompilerFacade();

        return new SourceAnalyzer([
            new PreloadDependenciesStage($this->getRunFacade(), $compilerFacade),
            new LexAndParseStage($compilerFacade),
            new ReadAndAnalyzeStage($compilerFacade),
        ]);
    }

    public function createProjectIndexer(): ProjectIndexerInterface
    {
        return new ProjectIndexer(
            $this->createSymbolExtractor(),
            $this->getConfig()->excludedIndexDirs(),
        );
    }

    public function createSymbolResolver(): SymbolResolverInterface
    {
        return new SymbolResolver();
    }

    public function createReferenceFinder(): ReferenceFinderInterface
    {
        return new ReferenceFinder();
    }

    public function createPointCompleter(): PointCompleterInterface
    {
        return new PointCompleter(
            $this->createPhelFnNormalizer(),
            $this->createNameReader(),
            $this->createFormReader(),
            new PhpInteropCompleter(),
        );
    }

    public function createFormReader(): FormReader
    {
        return new FormReader($this->getCompilerFacade());
    }

    public function createNameReader(): NameReader
    {
        return new NameReader($this->getCompilerFacade(), array_keys(NativeSymbolCatalog::definitions()));
    }

    public function createLocalBindingResolver(): LocalBindingResolver
    {
        return new LocalBindingResolver($this->createFormReader());
    }

    public function createSymbolAtPoint(): SymbolAtPoint
    {
        return new SymbolAtPoint(
            $this->createSymbolExtractor(),
            $this->createLocalBindingResolver(),
            $this->createLibraryFunctionFinder(),
        );
    }

    public function createLibraryFunctionFinder(): LibraryFunctionFinder
    {
        return $this->singleton(
            LibraryFunctionFinder::class,
            fn(): LibraryFunctionFinder => new LibraryFunctionFinder(
                $this->createPhelFnNormalizer(),
                $this->getConfig()->allNamespaces(),
                dirname(__DIR__, 3),
            ),
        );
    }

    public function createPhpInteropDocResolver(): PhpInteropDocResolver
    {
        return new PhpInteropDocResolver();
    }

    public function createPhelSignatureResolver(): PhelSignatureResolver
    {
        return new PhelSignatureResolver($this->createSymbolMetadataFinder());
    }

    public function createApiDaemon(ApiFacade $facade): ApiDaemon
    {
        return new ApiDaemon($facade);
    }

    public function createSymbolExtractor(): SymbolExtractor
    {
        return new SymbolExtractor(
            $this->getCompilerFacade(),
        );
    }

    public function createSymbolMetadataFinder(): SymbolMetadataFinderInterface
    {
        return new SymbolMetadataFinder(
            new Munge(),
            $this->createPhelFnNormalizer(),
            $this->getCompilerFacade()->getGlobalEnvironment(),
        );
    }

    public function getRunFacade(): RunFacadeInterface
    {
        return $this->getProvidedDependency(RunFacadeInterface::class);
    }

    private function createPhelFnLoader(): PhelFnLoaderInterface
    {
        return new PhelFnLoader(
            new PhelFunctionRuntimeLoader($this->getRunFacade(), $this->getCompilerFacade()),
        );
    }

    private function createPhelFnGroupKeyGenerator(): PhelFnGroupKeyGeneratorInterface
    {
        return new PhelFnGroupKeyGenerator();
    }

    private function getCompilerFacade(): CompilerFacadeInterface
    {
        return $this->getProvidedDependency(CompilerFacadeInterface::class);
    }
}

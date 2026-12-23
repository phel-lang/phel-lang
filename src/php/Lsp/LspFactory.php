<?php

declare(strict_types=1);

namespace Phel\Lsp;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Lint\LintFacade;
use Phel\Lsp\Application\Convert\CompletionConverter;
use Phel\Lsp\Application\Convert\DiagnosticConverter;
use Phel\Lsp\Application\Convert\LocationConverter;
use Phel\Lsp\Application\Convert\PositionConverter;
use Phel\Lsp\Application\Convert\SymbolInformationBuilder;
use Phel\Lsp\Application\Convert\SymbolKindMapper;
use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\Diagnostics\DiagnosticPublisher;
use Phel\Lsp\Application\Document\ContentChangeApplier;
use Phel\Lsp\Application\Document\DocumentStore;
use Phel\Lsp\Application\Document\SourceLines;
use Phel\Lsp\Application\Handler\CompletionHandler;
use Phel\Lsp\Application\Handler\DefinitionHandler;
use Phel\Lsp\Application\Handler\DidChangeHandler;
use Phel\Lsp\Application\Handler\DidCloseHandler;
use Phel\Lsp\Application\Handler\DidOpenHandler;
use Phel\Lsp\Application\Handler\DidSaveHandler;
use Phel\Lsp\Application\Handler\DocumentSymbolHandler;
use Phel\Lsp\Application\Handler\ExitHandler;
use Phel\Lsp\Application\Handler\FormattingHandler;
use Phel\Lsp\Application\Handler\HoverHandler;
use Phel\Lsp\Application\Handler\InitializedHandler;
use Phel\Lsp\Application\Handler\InitializeHandler;
use Phel\Lsp\Application\Handler\OnFreshIndex;
use Phel\Lsp\Application\Handler\ReferencesHandler;
use Phel\Lsp\Application\Handler\RenameCheck;
use Phel\Lsp\Application\Handler\RenameHandler;
use Phel\Lsp\Application\Handler\ShutdownHandler;
use Phel\Lsp\Application\Handler\SignatureHelpHandler;
use Phel\Lsp\Application\Handler\SymbolResolver;
use Phel\Lsp\Application\Handler\WorkspaceSymbolHandler;
use Phel\Lsp\Application\Rpc\LspServer;
use Phel\Lsp\Application\Rpc\MessageReader;
use Phel\Lsp\Application\Rpc\MessageWriter;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Rpc\RequestDispatcher;
use Phel\Lsp\Application\Rpc\ResponseBuilder;
use Phel\Lsp\Application\Rpc\StreamNotificationSink;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Application\Session\WorkspaceIndexer;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\FormatterFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;

/**
 * @extends AbstractFactory<LspConfig>
 *
 * @internal
 */
#[ServiceMap(method: 'getConfig', className: LspConfig::class)]
final class LspFactory extends AbstractFactory
{
    /**
     * @param resource $output
     */
    public function createServer($output): LspServer
    {
        $responses = $this->createResponseBuilder();
        $writer = $this->createMessageWriter();
        $sink = new StreamNotificationSink($writer, $responses, $output);
        $session = new Session($this->createDocumentStore(), $sink);
        $publisher = $this->createDiagnosticPublisher();
        $dispatcher = $this->createDispatcher($responses, $publisher);

        return new LspServer(
            $this->createMessageReader(),
            $writer,
            $dispatcher,
            $responses,
            $session,
            $publisher,
        );
    }

    public function createDispatcher(?ResponseBuilder $responses = null, ?DiagnosticPublisher $publisher = null): RequestDispatcher
    {
        $dispatcher = new RequestDispatcher($responses ?? $this->createResponseBuilder());

        $publisher ??= $this->createDiagnosticPublisher();
        $positions = $this->createPositionConverter();
        $uris = $this->createUriConverter();
        $locations = $this->createLocationConverter();
        $completions = $this->createCompletionConverter();
        $params = $this->createParamsExtractor();
        $symbols = $this->createSymbolResolver();
        $symbolBuilder = $this->createSymbolInformationBuilder();
        $indexer = new WorkspaceIndexer($this->getApiFacade(), $uris);

        $dispatcher->register(new InitializeHandler($this->getApiFacade(), $uris));
        $dispatcher->register(new InitializedHandler());
        $dispatcher->register(new ShutdownHandler());
        $dispatcher->register(new ExitHandler());

        $dispatcher->register(new DidOpenHandler($publisher, $params));
        $dispatcher->register(new DidChangeHandler($publisher, $params, $this->createContentChangeApplier()));
        $dispatcher->register(new DidCloseHandler($params, $publisher));
        $dispatcher->register(new DidSaveHandler($publisher, $indexer, $uris, $params));

        $dispatcher->register(new OnFreshIndex(new HoverHandler($this->getApiFacade(), $params, $symbols), $indexer, $params));
        $dispatcher->register(new OnFreshIndex(new DefinitionHandler($this->getApiFacade(), $locations, $params, $symbols), $indexer, $params));
        $dispatcher->register(new OnFreshIndex(new ReferencesHandler($this->getApiFacade(), $locations, $params, $symbols), $indexer, $params));
        $dispatcher->register(new OnFreshIndex(new CompletionHandler($this->getApiFacade(), $completions, $params), $indexer, $params));
        $dispatcher->register(new SignatureHelpHandler($this->getApiFacade(), $params));
        $dispatcher->register(new DocumentSymbolHandler($this->getApiFacade(), $symbolBuilder, $params));
        $dispatcher->register(new OnFreshIndex(new WorkspaceSymbolHandler($symbolBuilder), $indexer, $params));
        $renames = new RenameCheck($this->getApiFacade(), $indexer, $uris);
        $dispatcher->register(new OnFreshIndex(new RenameHandler($this->getApiFacade(), $positions, $uris, $params, $symbols, $renames), $indexer, $params));
        $dispatcher->register(new FormattingHandler($this->getFormatterFacade(), $params));

        return $dispatcher;
    }

    public function createMessageReader(): MessageReader
    {
        return new MessageReader();
    }

    public function createMessageWriter(): MessageWriter
    {
        return new MessageWriter();
    }

    public function createResponseBuilder(): ResponseBuilder
    {
        return new ResponseBuilder();
    }

    public function createDocumentStore(): DocumentStore
    {
        // The columns that go out are measured on what the editor has open.
        return $this->singleton(DocumentStore::class, static fn(): DocumentStore => new DocumentStore());
    }

    public function createPositionConverter(): PositionConverter
    {
        return new PositionConverter(new SourceLines($this->createDocumentStore(), $this->createUriConverter()));
    }

    public function createUriConverter(): UriConverter
    {
        // It knows the workspace of the client.
        return $this->singleton(UriConverter::class, static fn(): UriConverter => new UriConverter());
    }

    public function createLocationConverter(): LocationConverter
    {
        return new LocationConverter(
            $this->createPositionConverter(),
            $this->createUriConverter(),
        );
    }

    public function createDiagnosticConverter(): DiagnosticConverter
    {
        return new DiagnosticConverter(
            $this->createPositionConverter(),
            $this->createUriConverter(),
        );
    }

    public function createCompletionConverter(): CompletionConverter
    {
        return new CompletionConverter();
    }

    public function createSymbolKindMapper(): SymbolKindMapper
    {
        return new SymbolKindMapper();
    }

    public function createSymbolInformationBuilder(): SymbolInformationBuilder
    {
        return new SymbolInformationBuilder(
            $this->createPositionConverter(),
            $this->createUriConverter(),
            $this->createSymbolKindMapper(),
        );
    }

    public function createParamsExtractor(): ParamsExtractor
    {
        return new ParamsExtractor();
    }

    public function createContentChangeApplier(): ContentChangeApplier
    {
        return new ContentChangeApplier($this->createParamsExtractor());
    }

    public function createSymbolResolver(): SymbolResolver
    {
        return new SymbolResolver($this->getApiFacade());
    }

    public function createDiagnosticPublisher(): DiagnosticPublisher
    {
        return new DiagnosticPublisher(
            $this->getApiFacade(),
            $this->getLintFacade(),
            $this->createDiagnosticConverter(),
            LspConfig::defaultDiagnosticDebounceMs(),
        );
    }

    public function getApiFacade(): ApiFacadeInterface
    {
        return $this->getProvidedDependency(ApiFacadeInterface::class);
    }

    public function getLintFacade(): LintFacade
    {
        /** @var LintFacade $facade */
        $facade = $this->getProvidedDependency(LspProvider::FACADE_LINT);

        return $facade;
    }

    public function getFormatterFacade(): FormatterFacadeInterface
    {
        return $this->getProvidedDependency(FormatterFacadeInterface::class);
    }

    public function getRunFacade(): RunFacadeInterface
    {
        return $this->getProvidedDependency(RunFacadeInterface::class);
    }
}

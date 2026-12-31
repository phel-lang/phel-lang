<?php

declare(strict_types=1);

namespace Phel\Compiler;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Application\BestEffortFormReader;
use Phel\Compiler\Application\CodeCompiler;
use Phel\Compiler\Application\DebugLineTapController;
use Phel\Compiler\Application\EvalCompiler;
use Phel\Compiler\Application\GlobalEnvironmentManager;
use Phel\Compiler\Application\Lexer;
use Phel\Compiler\Application\MacroExpander;
use Phel\Compiler\Application\NamespaceEnvironmentSerializer;
use Phel\Compiler\Application\ParenthesesChecker;
use Phel\Compiler\Application\Parser;
use Phel\Compiler\Application\Reader;
use Phel\Compiler\Application\RecoveringFormReader;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\ReferCheckScope;
use Phel\Compiler\Domain\Analyzer\SymbolSuggestionProvider;
use Phel\Compiler\Domain\Cache\ReaderResultCacheInterface;
use Phel\Compiler\Domain\Compiler\CodeCompilerInterface;
use Phel\Compiler\Domain\Compiler\EvalCompilerInterface;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Deprecation\SupersededFormRejector;
use Phel\Compiler\Domain\Emitter\FileEmitter;
use Phel\Compiler\Domain\Emitter\FileEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\EmitMode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterFactory;
use Phel\Compiler\Domain\Emitter\OutputEmitter\OutputEmitterOptions;
use Phel\Compiler\Domain\Emitter\OutputEmitter\SourceMap\SourceMapGenerator;
use Phel\Compiler\Domain\Emitter\OutputEmitter\SourceMap\SourceMapState;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Compiler\Domain\Emitter\StatementEmitter;
use Phel\Compiler\Domain\Emitter\StatementEmitterInterface;
use Phel\Compiler\Domain\Evaluator\EvaluatorInterface;
use Phel\Compiler\Domain\Evaluator\InMemoryEvaluator;
use Phel\Compiler\Domain\Evaluator\RequireEvaluator;
use Phel\Compiler\Domain\Lexer\LexerInterface;
use Phel\Compiler\Domain\Parser\ExpressionParserFactory;
use Phel\Compiler\Domain\Parser\ParserInterface;
use Phel\Compiler\Domain\Reader\ExpressionReaderFactory;
use Phel\Compiler\Domain\Reader\KeywordAliasResolver;
use Phel\Compiler\Domain\Reader\QuasiquoteTransformer;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Compiler\Infrastructure\Cache\FileSystemReaderResultCache;
use Phel\Compiler\Infrastructure\Cache\NullReaderResultCache;
use Phel\Lang\TagHandlers\BuiltinTagHandlers;
use Phel\Lang\TagRegistry;
use Phel\Shared\CompileOptions;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Facade\FilesystemFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\MungeInterface;
use Phel\Shared\Printer\Printer;
use Phel\Shared\VersionResolver;

/**
 * @phpstan-import-type DeprecationRecord from CompilerFacadeInterface
 *
 * @extends AbstractFactory<CompilerConfig>
 *
 * @internal
 */
#[ServiceMap(method: 'getConfig', className: CompilerConfig::class)]
final class CompilerFactory extends AbstractFactory
{
    public function createEvalCompiler(): EvalCompilerInterface
    {
        return new EvalCompiler(
            $this->createLexer(),
            $this->createParser(),
            $this->createReader(),
            $this->createAnalyzer(),
            $this->createStatementEmitter(),
            new InMemoryEvaluator(),
        );
    }

    public function createCodeCompiler(CompileOptions $compileOptions): CodeCompilerInterface
    {
        return new CodeCompiler(
            $this->createLexer(),
            $this->createParser(),
            $this->createReader(),
            $this->createAnalyzer(),
            $this->createStatementEmitter($compileOptions->isSourceMapsEnabled()),
            $this->createFileEmitter($compileOptions->isSourceMapsEnabled()),
            $this->createEvaluator(),
            new NullReaderResultCache(),
        );
    }

    public function createCodeCompilerForCache(CompileOptions $compileOptions): CodeCompilerInterface
    {
        return new CodeCompiler(
            $this->createLexer(),
            $this->createParser(),
            $this->createReader(),
            $this->createAnalyzer(),
            $this->createStatementEmitter($compileOptions->isSourceMapsEnabled()),
            $this->createFileEmitterForCache($compileOptions->isSourceMapsEnabled()),
            $this->createEvaluator(),
            $this->createReaderResultCache(),
        );
    }

    public function createSymbolSuggestionProvider(): SymbolSuggestionProvider
    {
        return new SymbolSuggestionProvider();
    }

    public function createLexer(bool $withLocation = true): LexerInterface
    {
        return new Lexer($withLocation);
    }

    public function createReader(bool $readsWithoutEvaluating = false, bool $takesUnknownTags = false): ReaderInterface
    {
        BuiltinTagHandlers::registerAll(TagRegistry::getInstance());

        return new Reader(
            new ExpressionReaderFactory(),
            new QuasiquoteTransformer($this->getGlobalEnvironment()),
            new KeywordAliasResolver($this->getGlobalEnvironment(), $readsWithoutEvaluating),
            $takesUnknownTags,
        );
    }

    public function createSupersededFormRejector(): SupersededFormRejector
    {
        return new SupersededFormRejector();
    }

    public function createBestEffortFormReader(): BestEffortFormReader
    {
        return new BestEffortFormReader(
            $this->createLexer(),
            $this->createParser(),
            $this->createReader(readsWithoutEvaluating: true),
        );
    }

    public function createRecoveringFormReader(): RecoveringFormReader
    {
        return new RecoveringFormReader(
            $this->createLexer(),
            $this->createParser(),
            $this->createReader(readsWithoutEvaluating: true, takesUnknownTags: true),
        );
    }

    public function createParser(): ParserInterface
    {
        return new Parser(
            new ExpressionParserFactory(),
            $this->getGlobalEnvironment(),
        );
    }

    public function createAnalyzer(): AnalyzerInterface
    {
        $this->enableConfiguredDeprecationWarnings();

        return new Analyzer(
            $this->getGlobalEnvironment(),
            $this->getConfig()->assertsEnabled(),
        );
    }

    public function createStatementEmitter(bool $enableSourceMaps = true): StatementEmitterInterface
    {
        return new StatementEmitter(
            new SourceMapGenerator(),
            $this->createOutputEmitter($enableSourceMaps),
        );
    }

    public function createFileEmitter(bool $enableSourceMaps = true): FileEmitterInterface
    {
        return new FileEmitter(
            new SourceMapGenerator(),
            $this->createOutputEmitterWithMode(EmitMode::File, $enableSourceMaps),
        );
    }

    public function createOutputEmitter(bool $enableSourceMaps = true): OutputEmitterInterface
    {
        return $this->createOutputEmitterWithMode(EmitMode::Statement, $enableSourceMaps);
    }

    public function createEvaluator(): EvaluatorInterface
    {
        return new RequireEvaluator(
            $this->getFilesystemFacade(),
        );
    }

    public function createNamespaceEnvironmentSerializer(): NamespaceEnvironmentSerializer
    {
        return new NamespaceEnvironmentSerializer(
            $this->getGlobalEnvironment(),
        );
    }

    public function createMunge(): MungeInterface
    {
        return new Munge();
    }

    public function createMacroExpander(): MacroExpander
    {
        return new MacroExpander(
            $this->getGlobalEnvironment(),
        );
    }

    public function createParenthesesChecker(): ParenthesesChecker
    {
        return new ParenthesesChecker();
    }

    public function createGlobalEnvironmentManager(): GlobalEnvironmentManager
    {
        return new GlobalEnvironmentManager();
    }

    public function createDebugLineTapController(): DebugLineTapController
    {
        return new DebugLineTapController();
    }

    /**
     * The environment an analyzer call starts from when the caller has no
     * enclosing one. Built here so consumers outside the module never import
     * `Compiler\Domain\Analyzer\Environment` (#3048).
     */
    public function createEmptyNodeEnvironment(): NodeEnvironmentInterface
    {
        return NodeEnvironment::empty();
    }

    /**
     * Also reached from the CLI flag, through the facade: the switch is
     * process-wide, and this module owns it (#3048).
     */
    public function enableDeprecationWarnings(): void
    {
        DeprecationWarnings::enable();
    }

    public function deprecationWarningsEnabled(): bool
    {
        return $this->getConfig()->warnDeprecationsEnabled() || DeprecationWarnings::isEnabled();
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withoutDeprecations(callable $work): mixed
    {
        return DeprecationWarnings::withoutNotices($work);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withoutReferChecks(callable $work): mixed
    {
        return ReferCheckScope::without($work);
    }

    /**
     * @param list<DeprecationRecord> $records
     */
    public function replayDeprecations(array $records): void
    {
        DeprecationWarnings::replay($records);
    }

    private function createReaderResultCache(): ReaderResultCacheInterface
    {
        if (!$this->getConfig()->isIntermediateCacheEnabled()) {
            return new NullReaderResultCache();
        }

        return new FileSystemReaderResultCache(
            $this->getConfig()->getCacheDir(),
            VersionResolver::current(),
        );
    }

    private function createFileEmitterForCache(bool $enableSourceMaps = false): FileEmitterInterface
    {
        return new FileEmitter(
            new SourceMapGenerator(),
            $this->createOutputEmitterWithMode(EmitMode::Cache, $enableSourceMaps),
        );
    }

    private function createOutputEmitterWithMode(EmitMode $emitMode, bool $enableSourceMaps): OutputEmitter
    {
        return new OutputEmitter(
            $enableSourceMaps,
            new NodeEmitterFactory(),
            $this->createMunge(),
            Printer::readable(),
            new SourceMapState(),
            new OutputEmitterOptions($emitMode),
        );
    }

    private function getFilesystemFacade(): FilesystemFacadeInterface
    {
        return $this->getProvidedDependency(FilesystemFacadeInterface::class);
    }

    private function getGlobalEnvironment(): GlobalEnvironmentInterface
    {
        return $this->createGlobalEnvironmentManager()->initialize();
    }

    /**
     * Applies the `warn-deprecations` config key to the process-wide
     * deprecation switch, which the lexer, reader and analyzer all read.
     * Hooked here rather than on `createLexer()` because every compile
     * pipeline builds its analyzer up front, before a single token is
     * lexed, and the lexer-only consumers (linting, best-effort form
     * reading) are tooling paths that must stay quiet.
     */
    private function enableConfiguredDeprecationWarnings(): void
    {
        if (!$this->getConfig()->warnDeprecationsEnabled()) {
            return;
        }

        $this->enableDeprecationWarnings();
    }
}

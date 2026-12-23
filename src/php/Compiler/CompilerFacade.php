<?php

declare(strict_types=1);

namespace Phel\Compiler;

use Gacela\Framework\AbstractFacade;
use Gacela\Framework\Attribute\Cacheable;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Generator;
use Phel\Compiler\Application\Lexer;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Compiler\Domain\Lexer\TokenStream;
use Phel\Compiler\Domain\Parser\Exceptions\UnexpectedParserException;
use Phel\Compiler\Domain\Parser\Exceptions\UnfinishedParserException;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Lang\TypeInterface;
use Phel\Shared\CompileOptions;
use Phel\Shared\EmitterResult;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\FileException;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\FileNode;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\ReaderResult;

/**
 * @extends AbstractFacade<CompilerFactory>
 */
#[ServiceMap(method: 'getFactory', className: CompilerFactory::class)]
final class CompilerFacade extends AbstractFacade implements CompilerFacadeInterface
{
    /**
     * @throws AnalyzerException
     */
    public function analyze(
        mixed $x,
        NodeEnvironmentInterface $env,
    ): AbstractNode {
        return $this->getFactory()
            ->createAnalyzer()
            ->analyze($x, $env);
    }

    /**
     * @throws CompilerException|UnfinishedParserException
     *
     * @return mixed The result of the executed code
     */
    public function eval(
        string $phelCode,
        CompileOptions $compileOptions = new CompileOptions(),
    ): mixed {
        return $this->getFactory()
            ->createEvalCompiler()
            ->evalString($phelCode, $compileOptions);
    }

    public function evalForm(
        mixed $form,
        CompileOptions $compileOptions = new CompileOptions(),
    ): mixed {
        return $this->getFactory()
            ->createEvalCompiler()
            ->evalForm($form, $compileOptions);
    }

    /**
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    public function compile(
        string $phelCode,
        CompileOptions $compileOptions = new CompileOptions(),
    ): EmitterResult {
        return $this->getFactory()
            ->createCodeCompiler($compileOptions)
            ->compileString($phelCode, $compileOptions);
    }

    /**
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    public function compileForCache(
        string $phelCode,
        CompileOptions $compileOptions = new CompileOptions(),
    ): EmitterResult {
        return $this->getFactory()
            ->createCodeCompilerForCache($compileOptions)
            ->compileString($phelCode, $compileOptions);
    }

    /**
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    public function compileForm(
        float|bool|int|string|TypeInterface|null $form,
        CompileOptions $compileOptions = new CompileOptions(),
    ): EmitterResult {
        return $this->getFactory()
            ->createCodeCompiler($compileOptions)
            ->compileForm($form, $compileOptions);
    }

    /**
     * @throws LexerValueException
     */
    public function lexString(
        string $code,
        string $source = Lexer::DEFAULT_SOURCE,
        bool $withLocation = true,
        int $startingLine = 1,
    ): TokenStream {
        return $this->getFactory()
            ->createLexer($withLocation)
            ->lexString($code, $source, $startingLine);
    }

    /**
     * @throws UnexpectedParserException
     * @throws UnfinishedParserException
     */
    public function parseNext(TokenStream $tokenStream): ?NodeInterface
    {
        return $this->getFactory()
            ->createParser()
            ->parseNext($tokenStream);
    }

    /**
     * @throws UnexpectedParserException
     * @throws UnfinishedParserException
     */
    public function parseAll(TokenStream $tokenStream): FileNode
    {
        return $this->getFactory()
            ->createParser()
            ->parseAll($tokenStream);
    }

    /**
     * @throws ReaderException
     */
    public function read(NodeInterface $parseTree): ReaderResult
    {
        return $this->getFactory()
            ->createReader()
            ->read($parseTree);
    }

    /**
     * @throws AnalyzerException
     */
    public function rejectSupersededForms(mixed $form): void
    {
        $this->getFactory()
            ->createSupersededFormRejector()
            ->rejectIfWritten($form);
    }

    /**
     * @return Generator<int, bool|float|int|string|TypeInterface|null, mixed, bool>
     */
    public function readFormsBestEffort(
        string $code,
        string $source = Lexer::DEFAULT_SOURCE,
    ): Generator {
        return $this->getFactory()
            ->createBestEffortFormReader()
            ->readForms($code, $source);
    }

    /**
     * @return Generator<int, bool|float|int|string|TypeInterface|null, mixed, ?int>
     */
    public function readFormsWithGaps(
        string $code,
        string $source = Lexer::DEFAULT_SOURCE,
    ): Generator {
        return $this->getFactory()
            ->createRecoveringFormReader()
            ->readForms($code, $source);
    }

    #[Cacheable]
    public function encodeNs(string $namespace): string
    {
        return $this->cached(fn(): string => $this->getFactory()->createMunge()->encodePhpNs($namespace));
    }

    public function hasBalancedParentheses(string $code): bool
    {
        return $this->getFactory()
            ->createParenthesesChecker()
            ->hasBalancedParentheses($this->lexString($code));
    }

    public function initializeGlobalEnvironment(): void
    {
        $this->getFactory()
            ->createGlobalEnvironmentManager()
            ->initialize();
    }

    /**
     * @param list<string> $retainedNamespaces
     */
    public function forgetProjectNamespaces(array $retainedNamespaces): void
    {
        $this->getFactory()->createGlobalEnvironmentManager()->forgetProjectNamespaces($retainedNamespaces);
    }

    public function resetGlobalEnvironment(): void
    {
        $this->getFactory()
            ->createGlobalEnvironmentManager()
            ->reset();
    }

    public function isGlobalEnvironmentInitialized(): bool
    {
        return $this->getFactory()
            ->createGlobalEnvironmentManager()
            ->isInitialized();
    }

    public function getGlobalEnvironment(): GlobalEnvironmentInterface
    {
        return $this->getFactory()
            ->createGlobalEnvironmentManager()
            ->getInstance();
    }

    public function initializeNewGlobalEnvironment(): GlobalEnvironmentInterface
    {
        return $this->getFactory()
            ->createGlobalEnvironmentManager()
            ->initializeNew();
    }

    public function setGlobalEnvironment(GlobalEnvironmentInterface $env): void
    {
        $this->getFactory()
            ->createGlobalEnvironmentManager()
            ->setInstance($env);
    }

    public function enableDebugLineTap(?string $phelFileFilter = null, string $logPath = './phel-debug.log'): void
    {
        $this->getFactory()
            ->createDebugLineTapController()
            ->enable($phelFileFilter, $logPath);
    }

    public function disableDebugLineTap(): void
    {
        $this->getFactory()
            ->createDebugLineTapController()
            ->disable();
    }

    public function macroexpand1(
        TypeInterface|string|float|int|bool|null $form,
    ): TypeInterface|string|float|int|bool|null {
        return $this->getFactory()
            ->createMacroExpander()
            ->macroexpand1($form);
    }

    public function macroexpand(
        TypeInterface|string|float|int|bool|null $form,
    ): TypeInterface|string|float|int|bool|null {
        return $this->getFactory()
            ->createMacroExpander()
            ->macroexpand($form);
    }

    public function getNamespaceEnvironmentData(string $namespace): array
    {
        return $this->getFactory()
            ->createNamespaceEnvironmentSerializer()
            ->capture($namespace);
    }

    public function restoreNamespaceEnvironmentData(string $namespace, array $envData): void
    {
        $this->getFactory()
            ->createNamespaceEnvironmentSerializer()
            ->restore($namespace, $envData);
    }

    public function emptyNodeEnvironment(): NodeEnvironmentInterface
    {
        return $this->getFactory()
            ->createEmptyNodeEnvironment();
    }

    public function enableDeprecationWarnings(): void
    {
        $this->getFactory()
            ->enableDeprecationWarnings();
    }

    public function deprecationWarningsEnabled(): bool
    {
        return $this->getFactory()
            ->deprecationWarningsEnabled();
    }

    public function replayDeprecations(array $records): void
    {
        $this->getFactory()
            ->replayDeprecations($records);
    }

    public function withoutDeprecations(callable $work): mixed
    {
        return $this->getFactory()
            ->withoutDeprecations($work);
    }

    public function withoutReferChecks(callable $work): mixed
    {
        return $this->getFactory()
            ->withoutReferChecks($work);
    }

    public function findSimilarNames(string $typed, array $candidates): array
    {
        return $this->getFactory()
            ->createSymbolSuggestionProvider()
            ->findSimilar($typed, $candidates);
    }
}

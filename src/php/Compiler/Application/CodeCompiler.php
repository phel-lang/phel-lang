<?php

declare(strict_types=1);

namespace Phel\Compiler\Application;

use Closure;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\InlinableFunctions;
use Phel\Compiler\Domain\Cache\CachedReaderResult;
use Phel\Compiler\Domain\Cache\ReaderResultCacheInterface;
use Phel\Compiler\Domain\Compiler\CodeCompilerInterface;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Deprecation\SupersededFormRejector;
use Phel\Compiler\Domain\Emitter\FileEmitterInterface;
use Phel\Compiler\Domain\Emitter\StatementEmitterInterface;
use Phel\Compiler\Domain\Evaluator\EvaluatorInterface;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Compiler\Domain\Lexer\LexerInterface;
use Phel\Compiler\Domain\Lexer\TokenStream;
use Phel\Compiler\Domain\Parser\Exceptions\AbstractParserException;
use Phel\Compiler\Domain\Parser\ParserInterface;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\ProfilerHookInterface;
use Phel\Lang\Registry;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Shared\CompileOptions;
use Phel\Shared\EmitterResult;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\FileException;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Phel\Shared\ReaderResult;

use function hrtime;

/**
 * @internal
 */
final readonly class CodeCompiler implements CodeCompilerInterface
{
    public function __construct(
        private LexerInterface $lexer,
        private ParserInterface $parser,
        private ReaderInterface $reader,
        private AnalyzerInterface $analyzer,
        private StatementEmitterInterface $statementEmitter,
        private FileEmitterInterface $fileEmitter,
        private EvaluatorInterface $evaluator,
        private ReaderResultCacheInterface $readerResultCache,
        private SupersededFormRejector $supersededFormRejector = new SupersededFormRejector(),
        private InlinableFunctions $inlinableFunctions = new InlinableFunctions(),
    ) {}

    /**
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     * @throws LexerValueException
     */
    public function compileString(string $phelCode, CompileOptions $compileOptions): EmitterResult
    {
        // Every deprecation this compile finds travels with the result, so
        // the compiled-code cache can replay it on a warm run (#3222).
        DeprecationWarnings::startRecording();
        $this->analyzer->enterCompileUnit();
        try {
            $result = $this->doCompileString($phelCode, $compileOptions);
        } finally {
            $unit = $this->analyzer->leaveCompileUnit();
            $deprecations = DeprecationWarnings::stopRecording();
        }

        return $result
            ->withDeprecations($deprecations)
            ->withUsedNamespaces($unit['uses'])
            ->withDeclaredTypes($unit['types']);
    }

    public function compileForm(
        float|bool|int|string|TypeInterface|null $form,
        CompileOptions $compileOptions,
    ): EmitterResult {
        $this->analyzer->setOptimizationLevel($compileOptions->getOptimizationLevel());
        $this->fileEmitter->startFile($compileOptions->getSource());
        $node = $this->analyzer->analyze($form, NodeEnvironment::empty());
        $this->emitNode($node, $compileOptions);
        $this->inlinableFunctions->keep($this->analyzer, $node, $compileOptions->getOptimizationLevel());
        return $this->fileEmitter->endFile($compileOptions->isSourceMapsEnabled());
    }

    /**
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     * @throws LexerValueException
     */
    private function doCompileString(string $phelCode, CompileOptions $compileOptions): EmitterResult
    {
        $hook = Registry::getProfilerHook();
        $source = $compileOptions->getSource();
        $optimizationLevel = $compileOptions->getOptimizationLevel();
        $this->analyzer->setOptimizationLevel($optimizationLevel);

        $cachedReaderResults = $this->readerResultCache->load($phelCode, $optimizationLevel);
        if ($cachedReaderResults !== null) {
            return $this->compileReaderResults($cachedReaderResults, $compileOptions, $hook, $source);
        }

        $tokenStream = $this->timed($hook, 'lex', $source, fn(): TokenStream => $this->lexer->lexString(
            $phelCode,
            $source,
            $compileOptions->getStartingLine(),
        ));

        $entries = [];
        $this->fileEmitter->startFile($source);
        while (true) {
            try {
                $parseTree = $this->timed($hook, 'parse', $source, fn(): ?NodeInterface => $this->parser->parseNext($tokenStream));

                if (!$parseTree instanceof NodeInterface) {
                    break;
                }

                if ($parseTree instanceof TriviaNodeInterface) {
                    continue;
                }

                $genBefore = Symbol::genCounter();
                $readerResult = $this->timed($hook, 'read', $source, fn(): ReaderResult => $this->reader->read($parseTree));
                $this->rejectSupersededForms($readerResult);
                $entries[] = new CachedReaderResult($readerResult, Symbol::genCounter() - $genBefore);
                $this->analyzeAndEmit($readerResult, $compileOptions, $hook, $source);
            } catch (AbstractParserException|LexerValueException|ReaderException $e) {
                throw new CompilerException($e, $e->getCodeSnippet());
            }
        }

        $this->readerResultCache->save($phelCode, $optimizationLevel, $entries);

        return $this->fileEmitter->endFile($compileOptions->isSourceMapsEnabled());
    }

    /**
     * Warm path: replay cached reader results through analysis + emission,
     * skipping lex/parse/read. The cached forms are analysed and evaluated in
     * order, reproducing a cold compile's output; each form's recorded
     * read-phase gensym delta is replayed first so the shared gensym counter
     * follows the trajectory the skipped read would have (auto-gensym `x#` and
     * the short-fn reader consume gensyms at read time).
     *
     * Replayed forms are deserialized Phel values, so anything used as a map
     * key must compare by value, not instance identity (see Keyword::equals) —
     * otherwise a cached keyword-keyed lookup silently misses on a warm replay.
     *
     * @param list<CachedReaderResult> $entries
     *
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    private function compileReaderResults(
        array $entries,
        CompileOptions $compileOptions,
        ?ProfilerHookInterface $hook,
        string $source,
    ): EmitterResult {
        $this->fileEmitter->startFile($source);
        foreach ($entries as $entry) {
            Symbol::advanceGenCounter($entry->gensymDelta);
            $this->analyzeAndEmit($entry->readerResult, $compileOptions, $hook, $source);
        }

        return $this->fileEmitter->endFile($compileOptions->isSourceMapsEnabled());
    }

    /**
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    private function analyzeAndEmit(
        ReaderResult $readerResult,
        CompileOptions $compileOptions,
        ?ProfilerHookInterface $hook,
        string $source,
    ): void {
        $this->analyzeAndEmitForm($readerResult->getAst(), $readerResult, $compileOptions, $hook, $source);
    }

    /**
     * Each form of a top-level `do` is analyzed, emitted and evaluated before
     * the next one, so a macro defined in one form expands in the next.
     *
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    private function analyzeAndEmitForm(
        mixed $form,
        ReaderResult $readerResult,
        CompileOptions $compileOptions,
        ?ProfilerHookInterface $hook,
        string $source,
    ): void {
        $compileForm = function (mixed $innerForm) use ($readerResult, $compileOptions, $hook, $source): void {
            $this->analyzeAndEmitForm($innerForm, $readerResult, $compileOptions, $hook, $source);
            $this->fileEmitter->endLine();
        };
        $node = $this->timed($hook, 'analyze', $source, fn(): AbstractNode => $this->analyze($form, $readerResult, $compileOptions, $compileForm));
        // We need to evaluate every statement because we may need it for macros.
        $this->timed($hook, 'emit', $source, fn() => $this->analyzer->outsideMacroExpansion(fn() => $this->emitNode($node, $compileOptions)));
        $this->inlinableFunctions->keep($this->analyzer, $node, $compileOptions->getOptimizationLevel());
    }

    /**
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function timed(?ProfilerHookInterface $hook, string $phase, string $source, callable $fn): mixed
    {
        if (!$hook instanceof ProfilerHookInterface) {
            return $fn();
        }

        $start = hrtime(true);
        $result = $fn();
        $hook->recordPhase($phase, $source, (hrtime(true) - $start) / 1_000_000);

        return $result;
    }

    /**
     * Runs on the cold path only. A warm reader-result hit was written by a
     * compile that already passed this check, and the cache key carries the
     * Phel version, so a cache from before the rule cannot be replayed.
     *
     * @throws CompilerException
     */
    private function rejectSupersededForms(ReaderResult $readerResult): void
    {
        try {
            $this->supersededFormRejector->rejectIfWritten($readerResult->getAst());
        } catch (AbstractLocatedException $locatedException) {
            throw new CompilerException($locatedException, $readerResult->getCodeSnippet());
        }
    }

    /**
     * @param Closure(mixed): void $compileForm
     *
     * @throws CompilerException
     */
    private function analyze(mixed $form, ReaderResult $readerResult, CompileOptions $compileOptions, Closure $compileForm): AbstractNode
    {
        $env = NodeEnvironment::empty();
        if ($compileOptions->isEmitAsExpression()) {
            try {
                return $this->analyzer->analyze($form, $env->withExpressionContext());
            } catch (AbstractLocatedException $locatedException) {
                throw new CompilerException($locatedException, $readerResult->getCodeSnippet());
            }
        }

        try {
            return $this->analyzer->analyzeTopLevel($form, $env, $compileForm);
        } catch (AbstractLocatedException $locatedException) {
            throw new CompilerException($locatedException, $readerResult->getCodeSnippet());
        }
    }

    /**
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    private function emitNode(AbstractNode $node, CompileOptions $compileOptions): void
    {
        $genCounterBefore = Symbol::genCounter();
        $captured = $this->fileEmitter->emitNodeCapturing($node, $compileOptions->isSourceMapsEnabled());

        if ($compileOptions->isEmitOnly()) {
            // `phel compile` advertises "Does not evaluate"; skipping the
            // evaluator preserves the dry-run contract. Same-snippet
            // defmacros will not be available to later forms in this
            // mode, which is the documented trade-off.
            //
            // The statement emission is skipped with it: its only consumer is
            // the evaluator, so in this mode it emitted a whole second copy of
            // every form to throw away. What it did leave behind is the gensym
            // ids it consumed, and the next form's temporaries are numbered
            // after those, so the counter is advanced by the same delta the
            // file pass just used. Both passes walk the same nodes through the
            // same emitters here, so the deltas match; measuring rather than
            // assuming the delta keeps that true if they ever stop matching.
            Symbol::advanceGenCounter(Symbol::genCounter() - $genCounterBefore);
            return;
        }

        if ($captured instanceof EmitterResult) {
            // The file emission never asked a mode question whose answer
            // differs under statement mode, so it is the same bytes the
            // statement emitter would have produced. Evaluate those instead of
            // producing them a second time. The gensym counter is advanced by
            // the delta the skipped pass would have consumed, for the reason
            // given above.
            Symbol::advanceGenCounter(Symbol::genCounter() - $genCounterBefore);
            $this->evaluator->eval($captured->getCodeWithSourceMap());

            return;
        }

        $phpCode = $this->statementEmitter
            ->emitNode($node, $compileOptions->isSourceMapsEnabled())
            ->getCodeWithSourceMap();

        $this->evaluator->eval($phpCode);
    }
}

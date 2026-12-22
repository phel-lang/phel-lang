<?php

declare(strict_types=1);

namespace Phel\Compiler\Application;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\InlinableFunctions;
use Phel\Compiler\Domain\Compiler\EvalCompilerInterface;
use Phel\Compiler\Domain\Deprecation\SupersededFormRejector;
use Phel\Compiler\Domain\Emitter\StatementEmitterInterface;
use Phel\Compiler\Domain\Evaluator\EvaluatorInterface;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Compiler\Domain\Lexer\LexerInterface;
use Phel\Compiler\Domain\Parser\Exceptions\AbstractParserException;
use Phel\Compiler\Domain\Parser\ParserInterface;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\TypeInterface;
use Phel\Shared\CompileOptions;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\FileException;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Phel\Shared\ReaderResult;

use function is_object;

/**
 * @internal
 */
final readonly class EvalCompiler implements EvalCompilerInterface
{
    public function __construct(
        private LexerInterface $lexer,
        private ParserInterface $parser,
        private ReaderInterface $reader,
        private AnalyzerInterface $analyzer,
        private StatementEmitterInterface $emitter,
        private EvaluatorInterface $evaluator,
        private SupersededFormRejector $supersededFormRejector = new SupersededFormRejector(),
        private InlinableFunctions $inlinableFunctions = new InlinableFunctions(),
    ) {}

    /**
     * Evaluates a provided Phel code.
     *
     * @throws CompiledCodeIsMalformedException
     * @throws CompilerException
     * @throws FileException
     * @throws LexerValueException
     *
     * @return mixed The result of the executed code
     */
    public function evalString(string $phelCode, CompileOptions $compileOptions): mixed
    {
        $this->analyzer->setOptimizationLevel($compileOptions->getOptimizationLevel());
        $tokenStream = $this->lexer->lexString($phelCode, $compileOptions->getSource(), $compileOptions->getStartingLine());

        $result = null;
        while (true) {
            try {
                $parseTree = $this->parser->parseNext($tokenStream);

                if (!$parseTree instanceof NodeInterface) {
                    return $result;
                }

                if (!$parseTree instanceof TriviaNodeInterface) {
                    $readerResult = $this->reader->read($parseTree);
                    $this->rejectSupersededForms($readerResult);
                    $node = $this->analyze($readerResult, $compileOptions);

                    $result = $this->evalNode($node, $compileOptions);
                }
            } catch (AbstractParserException|LexerValueException|ReaderException $e) {
                throw new CompilerException($e, $e->getCodeSnippet());
            }
        }
    }

    public function evalForm(mixed $form, CompileOptions $compileOptions): mixed
    {
        // Non-Phel objects (e.g. closures) are already evaluated values; return
        // them as-is to match Clojure's self-evaluating semantics.
        if (is_object($form) && !$form instanceof TypeInterface) {
            return $form;
        }

        $this->analyzer->setOptimizationLevel($compileOptions->getOptimizationLevel());
        $node = $this->analyzeTopLevel($form, $compileOptions);
        return $this->evalNode($node, $compileOptions);
    }

    /**
     * Each form of a top-level `do` but the last is evaluated before the next
     * is analyzed; the caller evaluates the returned node of the last.
     */
    private function analyzeTopLevel(mixed $form, CompileOptions $compileOptions): AbstractNode
    {
        return $this->analyzer->analyzeTopLevel(
            $form,
            NodeEnvironment::empty()->withReturnContext(),
            function (mixed $innerForm) use ($compileOptions): void {
                $node = $this->analyzeTopLevel($innerForm, $compileOptions);
                $this->analyzer->outsideMacroExpansion(fn(): mixed => $this->evalNode($node, $compileOptions));
            },
        );
    }

    /**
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
     * @throws CompilerException
     */
    private function analyze(ReaderResult $readerResult, CompileOptions $compileOptions): AbstractNode
    {
        try {
            return $this->analyzeTopLevel($readerResult->getAst(), $compileOptions);
        } catch (AbstractLocatedException $locatedException) {
            throw new CompilerException($locatedException, $readerResult->getCodeSnippet());
        }
    }

    /**
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     *
     * @return mixed The result of the executed code
     */
    private function evalNode(AbstractNode $node, CompileOptions $compileOptions): mixed
    {
        $code = $this->emitter->emitNode($node, $compileOptions->isSourceMapsEnabled())->getCodeWithSourceMap();
        $result = $this->evaluator->eval($code);
        $this->inlinableFunctions->keep($this->analyzer, $node, $compileOptions->getOptimizationLevel());

        return $result;
    }
}

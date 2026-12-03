<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Closure;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification\DoSimplifier;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\WithAnalyzerTrait;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;

use function array_slice;

/**
 * (do expr1 expr2 ...).
 *
 * Evaluates expressions sequentially, returns the last.
 *
 * @internal
 */
final class DoSymbol implements SpecialFormAnalyzerInterface
{
    use WithAnalyzerTrait;

    /**
     * @param PersistentListInterface<mixed> $list
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): AbstractNode
    {
        $sym = $list->first();
        if (!$sym instanceof Symbol || $sym->getName() !== Symbol::NAME_DO) {
            throw AnalyzerException::withLocation("This is not a 'do.", $list);
        }

        /** @var PersistentListInterface<mixed>|null $forms */
        $forms = $list->cdr();

        $compileForm = $this->analyzer->topLevelFormCompiler($list, $env);
        if ($compileForm instanceof Closure && $forms !== null) {
            $last = $forms->first();
            for ($rest = $forms->cdr(); $rest !== null; $rest = $rest->cdr()) {
                $compileForm($last);
                $last = $rest->first();
            }

            return $this->analyzer->analyze($last, $env);
        }

        $stmts = [];
        for (; $forms !== null; $forms = $forms->cdr()) {
            if ($forms->cdr() === null && $stmts === []) {
                // Only one statement?
                $envStmt = $env;
            } elseif ($forms->cdr() === null && $stmts !== []) {
                // Return statement
                $envStmt = $env->isContext(NodeEnvironment::CONTEXT_STATEMENT)
                    ? $env->withStatementContext()
                    : $env->withreturnContext();
            } else {
                // Inner statement
                $envStmt = $env->withStatementContext()->withDisallowRecurFrame();
            }

            $stmts[] = $this->analyzer->analyze($forms->first(), $envStmt);
        }

        if ($stmts === []) {
            $stmts[] = $this->analyzer->analyze(null, $env);
        }

        $node = new DoNode(
            $env,
            array_slice($stmts, 0, -1),
            array_last($stmts),
            $list->getStartLocation(),
        );

        return new DoSimplifier()->simplify($node);
    }
}

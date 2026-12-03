<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpNewNode;
use Phel\Compiler\Domain\Analyzer\BareHostClass;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\StructClass;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\WithAnalyzerTrait;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;

use function count;
use function preg_match;

/**
 * (php/new ClassName args...).
 *
 * Creates a new PHP object instance.
 *
 * @internal
 */
final class PhpNewSymbol implements SpecialFormAnalyzerInterface
{
    use WithAnalyzerTrait;

    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): PhpNewNode
    {
        $listCount = count($list);
        if ($listCount < 2) {
            throw AnalyzerException::withLocation("At least one arguments is required for 'php/new", $list, errorCode: ErrorCode::ARITY_ERROR);
        }

        $classEnv = $env->withExpressionContext()->withDisallowRecurFrame();
        $classExpr = $this->analyzeClassExpr($list->get(1), $classEnv);

        $forms = [];
        for ($rest = $list->rest()->cdr(); $rest !== null; $rest = $rest->cdr()) {
            $forms[] = $rest->first();
        }

        $args = new PhpInteropArgsAnalyzer($this->analyzer)->analyze($forms, $classEnv, 'php/new', $list);

        return new PhpNewNode(
            $env,
            $classExpr,
            $args,
            $list->getStartLocation(),
        );
    }

    private function analyzeClassExpr(mixed $classExpr, NodeEnvironmentInterface $env): AbstractNode
    {
        if (!$classExpr instanceof Symbol || $env->hasLocal($classExpr)) {
            return $this->analyzer->analyze($classExpr, $env);
        }

        $resolvedClassExpr = $this->analyzer->resolve($classExpr, $env);

        // A constructor names a class by position; see BareHostClass (#3064).
        $bareClass = BareHostClass::reread($classExpr, $resolvedClassExpr, $env, $this->analyzer);
        if ($bareClass instanceof PhpClassNameNode) {
            return $bareClass;
        }

        $structClass = StructClass::reread($resolvedClassExpr, $env);
        if ($structClass instanceof PhpClassNameNode) {
            return $structClass;
        }

        if ($resolvedClassExpr instanceof AbstractNode) {
            return $resolvedClassExpr;
        }

        if ($classExpr->getNamespace() !== null || !$this->looksLikeRootPhpClassName($classExpr->getName())) {
            return $this->analyzer->analyze($classExpr, $env);
        }

        $fqn = Symbol::create('\\' . $classExpr->getName());
        $fqn->copyLocationFrom($classExpr);

        return new PhpClassNameNode($env, $fqn, $classExpr->getStartLocation());
    }

    private function looksLikeRootPhpClassName(string $name): bool
    {
        return preg_match('/^[A-Za-z_]\w*$/', $name) === 1;
    }
}

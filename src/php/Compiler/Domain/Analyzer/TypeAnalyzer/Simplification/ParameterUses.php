<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\IfNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;

/**
 * Counts how often the body of a function reads one of its parameters.
 *
 * @internal
 */
final readonly class ParameterUses
{
    /**
     * @param bool $onlyForSure leaves the branches of an `if` out
     */
    public function count(string $name, AbstractNode $node, bool $onlyForSure = false): int
    {
        if ($node instanceof LocalVarNode) {
            return $node->getName()->getName() === $name ? 1 : 0;
        }

        if ($node instanceof CallNode) {
            $count = $this->count($name, $node->getFn(), $onlyForSure);
            foreach ($node->getArguments() as $arg) {
                $count += $this->count($name, $arg, $onlyForSure);
            }

            return $count;
        }

        if ($node instanceof IfNode) {
            $count = $this->count($name, $node->getTestExpr(), $onlyForSure);

            return $onlyForSure
                ? $count
                : $count + $this->count($name, $node->getThenExpr()) + $this->count($name, $node->getElseExpr());
        }

        if ($node instanceof VectorNode) {
            return $this->countInAll($name, $node->getArgs(), $onlyForSure);
        }

        if ($node instanceof SetNode) {
            return $this->countInAll($name, $node->getValues(), $onlyForSure);
        }

        if ($node instanceof MapNode) {
            return $this->countInAll($name, $node->getKeyValues(), $onlyForSure);
        }

        if ($node instanceof LetNode) {
            // A `let` shadow is a gensym, never a parameter name, so summing
            // the inits and the body counts only genuine parameter uses.
            $count = $this->count($name, $node->getBodyExpr(), $onlyForSure);
            foreach ($node->getBindings() as $binding) {
                $count += $this->count($name, $binding->getInitExpr(), $onlyForSure);
            }

            return $count;
        }

        if ($node instanceof DoNode) {
            $count = $this->count($name, $node->getRet(), $onlyForSure);
            foreach ($node->getStmts() as $stmt) {
                $count += $this->count($name, $stmt, $onlyForSure);
            }

            return $count;
        }

        return 0;
    }

    /**
     * @param array<int, AbstractNode> $nodes
     */
    private function countInAll(string $name, array $nodes, bool $onlyForSure): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            $count += $this->count($name, $node, $onlyForSure);
        }

        return $count;
    }
}

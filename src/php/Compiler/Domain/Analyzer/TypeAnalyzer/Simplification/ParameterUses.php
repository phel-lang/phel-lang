<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\BindingNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\IfNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;

use function array_all;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_search;
use function array_slice;
use function array_values;
use function in_array;

/**
 * Tells how the body of a function reads its parameters.
 *
 * @internal
 */
final readonly class ParameterUses
{
    /** No name of a local is empty. */
    private const string WORK = '';

    /**
     * Whether the body reads each of these parameters once, in this order, and
     * before it does anything else. Then the arguments can stand in their place:
     * they run as they do for a call.
     *
     * @param list<string> $names
     */
    public function readsFirst(array $names, AbstractNode $body): bool
    {
        $steps = $this->stepsOf($body);
        $firstWork = array_search(self::WORK, $steps, true);
        $reads = $firstWork === false ? $steps : array_slice($steps, 0, $firstWork);

        return array_values(array_intersect($reads, $names)) === $names
            && array_all($names, fn(string $name): bool => $this->count($name, $body) === 1);
    }

    /**
     * What the evaluation does first: the names of the locals it reads, and
     * `WORK` for a call that runs, a var that is read and a branch.
     *
     * @return list<string>
     */
    private function stepsOf(AbstractNode $node): array
    {
        if ($node instanceof LocalVarNode) {
            return [$node->getName()->getName()];
        }

        if ($node instanceof IfNode) {
            return [...$this->stepsOf($node->getTestExpr()), self::WORK];
        }

        if ($node instanceof CallNode) {
            $fn = $node->getFn();
            $isShortCircuit = $fn instanceof PhpVarNode && in_array($fn->getName(), ['and', 'or'], true);
            $args = $isShortCircuit ? array_slice($node->getArguments(), 0, 1) : $node->getArguments();

            return [...$this->stepsOfAll($fn instanceof LocalVarNode ? [$fn, ...$args] : $args), self::WORK];
        }

        return match (true) {
            $node instanceof LiteralNode => [],
            $node instanceof VectorNode => $this->stepsOfAll($node->getArgs()),
            $node instanceof SetNode => $this->stepsOfAll($node->getValues()),
            $node instanceof MapNode => $this->stepsOfAll($node->getKeyValues()),
            $node instanceof LetNode => $this->stepsOfAll([
                ...array_map(static fn(BindingNode $binding): AbstractNode => $binding->getInitExpr(), $node->getBindings()),
                $node->getBodyExpr(),
            ]),
            $node instanceof DoNode => $this->stepsOfAll([...$node->getStmts(), $node->getRet()]),
            default => [self::WORK],
        };
    }

    /**
     * @param array<int, AbstractNode> $nodes
     *
     * @return list<string>
     */
    private function stepsOfAll(array $nodes): array
    {
        return array_merge(...array_map($this->stepsOf(...), array_values($nodes)));
    }

    private function count(string $name, AbstractNode $node): int
    {
        if ($node instanceof LocalVarNode) {
            return $node->getName()->getName() === $name ? 1 : 0;
        }

        if ($node instanceof CallNode) {
            $count = $this->count($name, $node->getFn());
            foreach ($node->getArguments() as $arg) {
                $count += $this->count($name, $arg);
            }

            return $count;
        }

        if ($node instanceof IfNode) {
            return $this->count($name, $node->getTestExpr())
                + $this->count($name, $node->getThenExpr())
                + $this->count($name, $node->getElseExpr());
        }

        if ($node instanceof VectorNode) {
            return $this->countInAll($name, $node->getArgs());
        }

        if ($node instanceof SetNode) {
            return $this->countInAll($name, $node->getValues());
        }

        if ($node instanceof MapNode) {
            return $this->countInAll($name, $node->getKeyValues());
        }

        if ($node instanceof LetNode) {
            // A `let` shadow is a gensym, never a parameter name, so summing
            // the inits and the body counts only genuine parameter uses.
            $count = $this->count($name, $node->getBodyExpr());
            foreach ($node->getBindings() as $binding) {
                $count += $this->count($name, $binding->getInitExpr());
            }

            return $count;
        }

        if ($node instanceof DoNode) {
            $count = $this->count($name, $node->getRet());
            foreach ($node->getStmts() as $stmt) {
                $count += $this->count($name, $stmt);
            }

            return $count;
        }

        return 0;
    }

    /**
     * @param array<int, AbstractNode> $nodes
     */
    private function countInAll(string $name, array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            $count += $this->count($name, $node);
        }

        return $count;
    }
}

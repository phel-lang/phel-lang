<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\IfNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;

use function array_all;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_search;
use function array_slice;
use function array_sum;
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
            $isName = $fn instanceof GlobalVarNode || $fn instanceof PhpVarNode;

            return [...$this->stepsOfAll($isName ? $args : [$fn, ...$args]), self::WORK];
        }

        $children = $node instanceof GlobalVarNode ? null : ChildNodes::of($node);

        return $children === null ? [self::WORK] : $this->stepsOfAll($children);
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

        // A `let` shadow is a gensym, never a parameter name, so only the
        // genuine uses of the parameter are counted.
        return array_sum(array_map(
            fn(AbstractNode $child): int => $this->count($name, $child),
            ChildNodes::of($node) ?? [],
        ));
    }
}

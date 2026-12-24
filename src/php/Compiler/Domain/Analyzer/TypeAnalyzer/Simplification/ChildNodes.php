<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\BindingNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\IfNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;

use function array_filter;
use function array_map;
use function array_values;

/**
 * The parts of the forms {@see CallInliner} can move, in the order PHP runs them.
 *
 * @internal
 */
final class ChildNodes
{
    /**
     * @return list<AbstractNode>|null null for a form that is not known here
     */
    public static function of(AbstractNode $node): ?array
    {
        return match (true) {
            $node instanceof LiteralNode,
            $node instanceof LocalVarNode,
            $node instanceof GlobalVarNode,
            $node instanceof PhpVarNode => [],
            $node instanceof CallNode => [$node->getFn(), ...$node->getArguments()],
            $node instanceof IfNode => [$node->getTestExpr(), $node->getThenExpr(), $node->getElseExpr()],
            $node instanceof VectorNode => self::withMeta($node->getArgs(), $node->getMeta()),
            $node instanceof SetNode => self::withMeta($node->getValues(), $node->getMeta()),
            $node instanceof MapNode => self::withMeta($node->getKeyValues(), $node->getLiteralMeta()),
            $node instanceof LetNode => [
                ...array_map(static fn(BindingNode $binding): AbstractNode => $binding->getInitExpr(), $node->getBindings()),
                $node->getBodyExpr(),
            ],
            $node instanceof DoNode => [...$node->getStmts(), $node->getRet()],
            default => null,
        };
    }

    /**
     * @param array<int, AbstractNode> $elements
     *
     * @return list<AbstractNode>
     */
    private static function withMeta(array $elements, ?MapNode $meta): array
    {
        return array_values(array_filter([...$elements, $meta]));
    }
}

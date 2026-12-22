<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Lang\Collections\Map\PersistentMapInterface;

use function array_any;

/**
 * What {@see CallInliner} can splice of a function: the single pure expression
 * its body reduces to.
 *
 * Every answer rests on the analysed function and the metadata of its
 * definition, and neither changes afterwards. So a definition without such an
 * expression needs no tree kept for the calls that follow.
 *
 * @internal
 */
final readonly class InlinableBody
{
    public function __construct(
        private SymbolicPurityDetector $purity = new SymbolicPurityDetector(),
    ) {}

    /**
     * The body must be a `DoNode` with no leading statements, whose return
     * expression is structurally pure. A `^:pure` function asserts that its
     * own body is free of side effects, so the annotation is trusted instead.
     * An arity containing `recur` is a loop rather than an expression, and a
     * variadic one never matches a call by its number of arguments.
     *
     * @param PersistentMapInterface<mixed, mixed> $meta of the definition
     */
    public function of(FnNode $function, PersistentMapInterface $meta): ?AbstractNode
    {
        $body = $function->getBody();
        if ($function->getRecurs() || $function->isVariadic() || !$body instanceof DoNode || $body->getStmts() !== []) {
            return null;
        }

        $ret = $body->getRet();

        return $this->purity->isPureAnnotated($meta) || $this->purity->isPure($ret) ? $ret : null;
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta of the definition
     */
    public function existsIn(FnNodeInterface $definition, PersistentMapInterface $meta): bool
    {
        $arities = $definition instanceof MultiFnNode ? $definition->getFnNodes() : [$definition];

        return array_any(
            $arities,
            fn(FnNodeInterface $arity): bool => $arity instanceof FnNode && $this->of($arity, $meta) instanceof AbstractNode,
        );
    }
}

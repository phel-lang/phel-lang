<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpArrayPushNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpArraySetNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpArrayUnsetNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpRefNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\ReifyNode;
use Phel\Compiler\Domain\Analyzer\PhpReferenceParameters;
use Phel\Shared\Munge;

use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_unique;
use function array_values;
use function ltrim;

use const ARRAY_FILTER_USE_KEY;

/**
 * Collects the shadow names of locals that a node subtree writes to in place:
 * `(php/ref x)`, `(php/apush x ...)` and the like, and an argument that a PHP
 * function or a `^:by-ref` parameter takes by reference, so an emitter that wraps the subtree in an IIFE can capture those
 * locals with `use(&$x)` rather than by value (otherwise a by-reference PHP
 * parameter writes into the closure copy and the result is lost).
 *
 * Traversal stops at closure boundaries (`FnNode`, `MultiFnNode`, `ReifyNode`):
 * a `php/ref` inside a user closure binds against that closure's own capture,
 * not the wrapping IIFE, so forcing the outer capture by reference would not
 * help. Children come from the shared {@see NodeChildren} map; an unrecognised
 * node yields `[]` here (by-value fallback). That fallback is safe for a genuine
 * leaf, but a missed *container* silently drops a `php/ref` write — which is why
 * the child map is shared with {@see YieldDetector} rather than hand-copied
 * (the copy had already lost `SetNode`).
 *
 * @internal
 */
final class ByRefLocalCollector
{
    /**
     * @return list<string> de-duplicated shadow names of by-reference locals
     */
    public function collect(AbstractNode $node): array
    {
        $names = [];
        $this->walk($node, $names);

        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $names
     */
    private function walk(AbstractNode $node, array &$names): void
    {
        if ($node instanceof PhpRefNode) {
            $names[] = $node->getName()->getName();
            return;
        }

        if ($node instanceof FnNode || $node instanceof MultiFnNode || $node instanceof ReifyNode) {
            return;
        }

        $written = match (true) {
            $node instanceof PhpArraySetNode,
            $node instanceof PhpArrayPushNode,
            $node instanceof PhpArrayUnsetNode => [$node->getArrayExpr()],
            $node instanceof CallNode => $this->argumentsByReference($node),
            default => [],
        };
        foreach ($written as $target) {
            if ($target instanceof LocalVarNode) {
                $names[] = $target->getName()->getName();
            }
        }

        foreach (NodeChildren::of($node) ?? [] as $child) {
            $this->walk($child, $names);
        }
    }

    /**
     * @return list<AbstractNode>
     */
    private function argumentsByReference(CallNode $call): array
    {
        $fn = $call->getFn();
        $arguments = $call->getArguments();
        if ($fn instanceof PhpVarNode) {
            return array_values(array_filter(
                $arguments,
                static fn(int $position): bool => PhpReferenceParameters::takes(ltrim($fn->getAbsoluteName(), '\\'), $position),
                ARRAY_FILTER_USE_KEY,
            ));
        }

        if (!$fn instanceof GlobalVarNode) {
            return [];
        }

        $positions = FixedAritySlots::referencePositions(new Munge()->encodeRegistryKey($fn->getNamespace()), $fn->getName()->getName());

        return array_values(array_intersect_key($arguments, array_flip($positions)));
    }
}

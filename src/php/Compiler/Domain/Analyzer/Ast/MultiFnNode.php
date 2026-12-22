<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Ast;

use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;

use function array_filter;
use function array_map;
use function array_reduce;
use function array_values;
use function in_array;
use function is_bool;
use function max;
use function min;
use function range;

/**
 * @internal
 */
final class MultiFnNode extends AbstractNode implements FnNodeInterface
{
    /**
     * @param list<FnNode> $fnNodes
     */
    public function __construct(
        NodeEnvironmentInterface $env,
        private readonly array $fnNodes,
        ?SourceLocation $sourceLocation = null,
        private readonly ?Symbol $name = null,
    ) {
        parent::__construct($env, $sourceLocation);
    }

    public function getName(): ?Symbol
    {
        return $this->name;
    }

    /**
     * @return list<FnNode>
     */
    public function getFnNodes(): array
    {
        return $this->fnNodes;
    }

    public function getMinArity(): int
    {
        $arities = array_map(static fn(FnNode $n): int => $n->getMinArity(), $this->fnNodes);

        return $arities === [] ? 0 : min($arities);
    }

    /**
     * Returns the maximum arity, or null if the function is variadic.
     */
    public function getMaxArity(): ?int
    {
        if ($this->isVariadic()) {
            return null;
        }

        $arities = array_map(static fn(FnNode $n): int => $n->getMinArity(), $this->fnNodes);

        return $arities === [] ? 0 : max($arities);
    }

    /**
     * Returns true if any of the function overloads is variadic.
     */
    public function isVariadic(): bool
    {
        return array_reduce(
            $this->fnNodes,
            static fn(bool $carry, FnNode $n): bool => $carry || $n->isVariadic(),
            false,
        );
    }

    /**
     * The places where `__invoke` can take a reference. PHP refuses a literal
     * there, so each arity that has the place has to mark it `^:by-ref`.
     *
     * @return list<int>
     */
    public function getReferencePositions(): array
    {
        return array_values(array_filter(
            range(0, $this->widestFixedPart()),
            function (int $position): bool {
                $marks = $this->marksAt($position);

                return $marks !== [] && !in_array(false, $marks, true);
            },
        ));
    }

    /**
     * The `^:by-ref` parameters at a place that another arity takes by value.
     *
     * @return list<Symbol>
     */
    public function getLostReferences(): array
    {
        $lost = [];
        foreach ($this->fnNodes as $fnNode) {
            for ($position = 0; $position < $fnNode->getMinArity(); ++$position) {
                if ($fnNode->takesReferenceAt($position) === true && in_array(false, $this->marksAt($position), true)) {
                    $lost[] = $fnNode->getParams()[$position];
                }
            }
        }

        return $lost;
    }

    public function arityFor(int $argCount): ?FnNode
    {
        foreach ($this->fnNodes as $fnNode) {
            $match = $fnNode->arityFor($argCount);
            if ($match instanceof FnNode) {
                return $match;
            }
        }

        return null;
    }

    private function widestFixedPart(): int
    {
        return max([0, ...array_map(static fn(FnNode $n): int => $n->getMinArity(), $this->fnNodes)]);
    }

    /**
     * @return list<bool> of the arities that have the place
     */
    private function marksAt(int $position): array
    {
        return array_values(array_filter(
            array_map(static fn(FnNode $n): ?bool => $n->takesReferenceAt($position), $this->fnNodes),
            is_bool(...),
        ));
    }
}

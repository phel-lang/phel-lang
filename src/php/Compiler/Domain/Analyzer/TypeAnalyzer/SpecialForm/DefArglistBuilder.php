<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;

use function array_pop;
use function array_slice;

/**
 * Builds a def's `:arglists` metadata from the analyzed fn node(s), as in
 * Clojure: a list holding one parameter vector per arity, in source order,
 * with destructuring forms as written. `$skipFirst` drops leading macro
 * implicit params (`&form`/`&env`) so the arglists show the user-visible
 * signature.
 *
 * @internal
 */
final readonly class DefArglistBuilder
{
    /**
     * @return PersistentListInterface<mixed>
     */
    public function buildFnNodeArglists(FnNode $fnNode, int $skipFirst = 0): PersistentListInterface
    {
        return Phel::list([$this->paramsVector($fnNode, $skipFirst)]);
    }

    /**
     * @return PersistentListInterface<mixed>
     */
    public function buildMultiFnNodeArglists(MultiFnNode $multiFnNode, int $skipFirst = 0): PersistentListInterface
    {
        $vectors = [];
        foreach ($multiFnNode->getFnNodes() as $fnNode) {
            $vectors[] = $this->paramsVector($fnNode, $skipFirst);
        }

        return Phel::list($vectors);
    }

    /**
     * @return PersistentVectorInterface<mixed>
     */
    private function paramsVector(FnNode $fnNode, int $skipFirst): PersistentVectorInterface
    {
        $sourceParams = $fnNode->getSourceParams();
        if ($sourceParams instanceof PersistentVectorInterface) {
            return Phel::vector(array_slice($sourceParams->toArray(), $skipFirst));
        }

        $params = array_slice($fnNode->getParams(), $skipFirst);
        if ($fnNode->isVariadic() && $params !== []) {
            $restParam = array_pop($params);
            $params[] = Symbol::create('&');
            $params[] = $restParam;
        }

        return Phel::vector($params);
    }
}

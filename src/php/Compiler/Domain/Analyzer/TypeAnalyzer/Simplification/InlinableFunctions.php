<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Symbol;

/**
 * Decides which definitions stay in memory for {@see CallInliner}: those some
 * call can inline, at the level that inlines. With the trees of all compiled
 * functions alive, PHP's cycle collector took half the time of a cold test run,
 * since it walks everything alive each time it runs.
 *
 * @internal
 */
final readonly class InlinableFunctions
{
    public function __construct(
        private InlinableBody $body = new InlinableBody(),
    ) {}

    /**
     * Drops what an earlier definition of the name left when this one is not
     * inlinable: a later call would get the old body.
     *
     * @param AbstractNode                         $init of the definition, a function or any other value
     * @param PersistentMapInterface<mixed, mixed> $meta of the definition
     */
    public function keep(
        AnalyzerInterface $analyzer,
        string $namespace,
        Symbol $name,
        AbstractNode $init,
        PersistentMapInterface $meta,
    ): void {
        if (!$init instanceof FnNodeInterface
            || $analyzer->getOptimizationLevel() < 2
            || !$this->body->existsIn($init, $meta)
        ) {
            $init = null;
        }

        $analyzer->setDefFnNode($namespace, $name, $init);
    }
}

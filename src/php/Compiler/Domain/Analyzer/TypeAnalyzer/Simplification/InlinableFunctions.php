<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\Simplification;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\DefNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNodeInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;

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
     * Takes a top-level form once it has run. A definition inside another form
     * may never run, and a `defonce` leaves an earlier value alone, so a call
     * to either looks the function up instead of getting its body.
     */
    public function keep(AnalyzerInterface $analyzer, AbstractNode $topLevelForm, int $optimizationLevel): void
    {
        if ($optimizationLevel < 2 || !$topLevelForm instanceof DefNode || $topLevelForm->isDefonce()) {
            return;
        }

        $namespace = $topLevelForm->getNamespace();
        $name = $topLevelForm->getName();
        $function = $topLevelForm->getInit();
        $meta = $analyzer->getDefinition($namespace, $name);
        if ($function instanceof FnNodeInterface
            && $meta instanceof PersistentMapInterface
            && $this->body->existsIn($function, $meta)
        ) {
            $analyzer->setDefFnNode($namespace, $name, $function);
        }
    }
}

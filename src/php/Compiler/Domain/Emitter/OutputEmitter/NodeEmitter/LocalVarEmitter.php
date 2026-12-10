<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;

use function assert;

/**
 * @internal
 */
final class LocalVarEmitter implements NodeEmitterInterface
{
    use WithOutputEmitterTrait;

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof LocalVarNode);

        $location = $node->getStartSourceLocation();
        $this->outputEmitter->emitContextPrefix($node->getEnv(), $location);
        $this->outputEmitter->emitPhpVariable($node->getName(), $location);
        $this->outputEmitter->emitContextSuffix($node->getEnv(), $location);
    }
}

<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\LoadNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Lang\SourceLocation;
use Phel\Shared\SourceMap\SourcePathMarker;

use function assert;

/**
 * Emits the call that finds and runs what a `(load ...)` form names.
 *
 * @internal
 */
final class LoadEmitter implements NodeEmitterInterface
{
    use WithOutputEmitterTrait;

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof LoadNode);
        $location = $node->getStartSourceLocation();

        $this->outputEmitter->emitContextPrefix($node->getEnv(), $location);
        $this->outputEmitter->emitStr('\Phel\Run\Runtime\PhelSourceLoader::load(', $location);
        $this->outputEmitter->emitLiteral($node->getCallerNamespace());
        $this->outputEmitter->emitStr(', ');
        $this->outputEmitter->emitLiteral($node->getPath());

        $options = $this->outputEmitter->getOptions();
        if ($options->isFileEmitMode()) {
            $this->outputEmitter->emitStr(', artifactDirectory: __DIR__');
        } elseif ($location instanceof SourceLocation) {
            $this->outputEmitter->emitStr(', callerFile: ');
            if (!$options->isStatementEmitMode()) {
                // A build puts the path of the copy in the artifact in its place.
                $this->outputEmitter->emitStr(SourcePathMarker::encode($location->getFile(), false));
            }

            $this->outputEmitter->emitLiteral($location->getFile());
        }

        $this->outputEmitter->emitStr(')', $location);
        $this->outputEmitter->emitContextSuffix($node->getEnv(), $location);
    }
}

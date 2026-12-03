<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\AtomMethodSpecialization;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhelCoreCall;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\Atom;
use Phel\Lang\ReferenceCheck;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;

/**
 * Specialisation gated by {@see AtomMethodSpecialization}: `(deref x)` and
 * `(reset! v val)` lowered to the direct method call on the target, skipping
 * the registry lookup.
 *
 * @internal
 */
final readonly class AtomMethodCallEmitter implements SpecializedCallEmitterInterface
{
    public function __construct(
        private OutputEmitterInterface $outputEmitter,
    ) {}

    /**
     * `(deref x)` / `(reset! v val)` — emit the direct method call on
     * the target, skipping the registry lookup. An `Atom` goes straight
     * through; any other receiver passes {@see ReferenceCheck}, which keeps
     * every reference type working and throws a Phel error for the rest.
     */
    public function tryEmit(CallNode $node): bool
    {
        $shape = AtomMethodSpecialization::atomMethodCall($node);
        if ($shape === null) {
            return false;
        }

        [$method, $argIndices] = $shape;
        $args = $node->getArguments();
        $loc = $node->getStartSourceLocation();

        $this->outputEmitter->emitStr('(', $loc);
        $this->emitCheckedReceiver($args[0], $method, PhelCoreCall::nameOf($node) ?? $method, $loc);
        $this->outputEmitter->emitStr('->' . $method . '(', $loc);
        foreach ($argIndices as $i => $idx) {
            if ($i > 0) {
                $this->outputEmitter->emitStr(', ', $loc);
            }

            $this->outputEmitter->emitNode($args[$idx]);
        }

        $this->outputEmitter->emitStr('))', $loc);
        return true;
    }

    /**
     * `($x instanceof Atom ? $x : ReferenceCheck::requireMethod($x, ...))`. A
     * receiver that is not a local is evaluated once into a temporary.
     */
    private function emitCheckedReceiver(AbstractNode $receiver, string $method, string $fnName, ?SourceLocation $loc): void
    {
        $temp = $receiver instanceof LocalVarNode ? null : Symbol::gen('__phel_ref_');

        $this->outputEmitter->emitStr('(', $loc);
        if ($temp instanceof Symbol) {
            $this->outputEmitter->emitStr('(', $loc);
            $this->outputEmitter->emitPhpVariable($temp, $loc);
            $this->outputEmitter->emitStr(' = ', $loc);
            $this->outputEmitter->emitNode($receiver);
            $this->outputEmitter->emitStr(')', $loc);
        } else {
            $this->outputEmitter->emitNode($receiver);
        }

        $this->outputEmitter->emitStr(' instanceof \\' . Atom::class . ' ? ', $loc);
        $this->emitReceiverRead($receiver, $temp, $loc);
        $this->outputEmitter->emitStr(' : \\' . ReferenceCheck::class . '::requireMethod(', $loc);
        $this->emitReceiverRead($receiver, $temp, $loc);
        $this->outputEmitter->emitStr(", '" . $method . "', '" . $fnName . "'))", $loc);
    }

    private function emitReceiverRead(AbstractNode $receiver, ?Symbol $temp, ?SourceLocation $loc): void
    {
        if ($temp instanceof Symbol) {
            $this->outputEmitter->emitPhpVariable($temp, $loc);
        } else {
            $this->outputEmitter->emitNode($receiver);
        }
    }
}

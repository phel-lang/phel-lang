<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized;

use InvalidArgumentException;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\TypePredicateSpecialization;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;

use function sprintf;
use function str_contains;

/**
 * Specialisations gated by {@see TypePredicateSpecialization}: the numeric
 * sign predicates `(zero? x)` / `(pos? x)` / `(neg? x)` and the type
 * predicates (`int?`, `map?`, `vector?`, `seq?`, ...), each inlined to a
 * native comparison or `instanceof` fragment.
 *
 * @internal
 */
final readonly class TypePredicateCallEmitter implements SpecializedCallEmitterInterface
{
    public function __construct(
        private OutputEmitterInterface $outputEmitter,
    ) {}

    public function tryEmit(CallNode $node): bool
    {
        if ($this->tryEmitNumericPredicate($node)) {
            return true;
        }

        return $this->tryEmitTypePredicate($node);
    }

    /**
     * `(zero? x)` / `(pos? x)` / `(neg? x)` on a value with the type `int` or
     * `float`. A tag on a `let` or `loop` binding is not checked, so a `^float`
     * can be the integer 0.
     */
    private function tryEmitNumericPredicate(CallNode $node): bool
    {
        $name = TypePredicateSpecialization::isNumericPredicate($node);
        if ($name === null) {
            return false;
        }

        $this->emitFragment($node, match ($name) {
            'zero?' => '(%1$s === 0 || %2$s === 0.0)',
            'pos?' => '(%1$s > 0)',
            'neg?' => '(%1$s < 0)',
            // isNumericPredicate only ever returns these three names.
            default => throw new InvalidArgumentException(sprintf('Unhandled numeric predicate: %s', $name)),
        });

        return true;
    }

    private function tryEmitTypePredicate(CallNode $node): bool
    {
        $fragment = TypePredicateSpecialization::typePredicateFragment($node);
        if ($fragment === null) {
            return false;
        }

        $this->emitFragment($node, $fragment);

        return true;
    }

    /**
     * @param string $fragment `%2$s` stands where the argument is read again
     */
    private function emitFragment(CallNode $node, string $fragment): void
    {
        $argument = $node->getArguments()[0];
        if (str_contains($fragment, '%2$s')) {
            $repeated = RepeatedArgument::of($argument, $this->outputEmitter);
            $php = sprintf($fragment, $repeated->first, $repeated->again);
        } else {
            $php = sprintf($fragment, $this->outputEmitter->captureNodeAsExpression($argument));
        }

        $this->outputEmitter->emitStr($php, $node->getStartSourceLocation());
    }
}

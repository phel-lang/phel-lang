<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized;

use InvalidArgumentException;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\TagNormalizer;
use Phel\Compiler\Domain\Emitter\OutputEmitter\TypePredicateSpecialization;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;

use function sprintf;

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
     * `(zero? x)` / `(pos? x)` / `(neg? x)` on an `int` / `float`
     * tagged local — emit the native comparison directly.
     */
    private function tryEmitNumericPredicate(CallNode $node): bool
    {
        $name = TypePredicateSpecialization::isNumericPredicate($node);
        if ($name === null) {
            return false;
        }

        $loc = $node->getStartSourceLocation();
        $argument = $node->getArguments()[0];
        $this->outputEmitter->emitStr('(', $loc);
        $this->outputEmitter->emitNode($argument);

        $op = match ($name) {
            'zero?' => TagNormalizer::ofNode($argument) === 'float' ? ' === 0.0' : ' === 0',
            'pos?' => ' > 0',
            'neg?' => ' < 0',
            // isNumericPredicate only ever returns these three names.
            default => throw new InvalidArgumentException(sprintf('Unhandled numeric predicate: %s', $name)),
        };

        $this->outputEmitter->emitStr($op . ')', $loc);
        return true;
    }

    /**
     * `map?`, `vector?` and `seq?` check the value more than once. A local is
     * read again as it is; any other argument is evaluated once into `$__subject`.
     */
    private function tryEmitTypePredicate(CallNode $node): bool
    {
        $fragment = TypePredicateSpecialization::typePredicateFragment($node);
        if ($fragment === null) {
            return false;
        }

        $loc = $node->getStartSourceLocation();

        $argument = $node->getArguments()[0];
        $first = $this->outputEmitter->captureNodeAsExpression($argument);
        $again = $first;
        if (str_contains($fragment, '%2$s') && !$argument instanceof LocalVarNode) {
            $first = '($__subject = ' . $first . ')';
            $again = '$__subject';
        }

        $this->outputEmitter->emitStr(sprintf($fragment, $first, $again), $loc);
        return true;
    }
}

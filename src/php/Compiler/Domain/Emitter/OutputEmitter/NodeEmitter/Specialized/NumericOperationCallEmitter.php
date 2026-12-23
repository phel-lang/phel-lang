<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NumericOperationSpecialization;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\Keyword;

use function count;
use function sprintf;

/**
 * Specialisations gated by {@see NumericOperationSpecialization}: the
 * `(not (= a b))` peephole, variadic numeric / ordering chains over tagged
 * numeric locals, and the two-arg arithmetic / comparison binary ops. Each
 * collapses the `NumericOperations` polymorphic dispatch to native PHP
 * operators when the analyser has proven the operands primitive.
 *
 * @internal
 */
final readonly class NumericOperationCallEmitter implements SpecializedCallEmitterInterface
{
    /** Rooted, since a compiled file has a namespace of its own. */
    private const string HAS_COPIES = '\\' . Keyword::class . '::$hasCopies';

    public function __construct(
        private OutputEmitterInterface $outputEmitter,
    ) {}

    public function tryEmit(CallNode $node): bool
    {
        if ($this->tryEmitNotEqPeephole($node)) {
            return true;
        }

        // After the `=` peephole on purpose: a typed `=` operand is itself a
        // bool, so both match `(not (= a b))` and `!==` beats `!(===)`.
        if ($this->tryEmitNotOverBool($node)) {
            return true;
        }

        if ($this->tryEmitTypedVariadicChain($node)) {
            return true;
        }

        if ($this->tryEmitTypedIncDec($node)) {
            return true;
        }

        if ($this->tryEmitSquare($node)) {
            return true;
        }

        return $this->tryEmitTypedBinaryOp($node);
    }

    /**
     * Single-arg `(inc x)` / `(dec x)` over a tagged primitive operand:
     * emits `($x + 1)` / `($x - 1)` directly, skipping the
     * `phel.core/inc` / `phel.core/dec` registry dispatch and the
     * `NumericOperations::add`/`subtract` call. The literal `1` matches
     * the right operand the runtime defns add/subtract.
     *
     * Eligibility lives on {@see NumericOperationSpecialization::typedIncDecOp()}.
     */
    private function tryEmitTypedIncDec(CallNode $node): bool
    {
        $op = NumericOperationSpecialization::typedIncDecOp($node);
        if ($op === null) {
            return false;
        }

        $args = $node->getArguments();
        $loc = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr('(', $loc);
        $this->outputEmitter->emitNode($args[0]);
        $this->outputEmitter->emitStr(' ' . $op . ' 1)', $loc);
        return true;
    }

    /**
     * `(not x)` where `x` is a guaranteed PHP bool: emits `(!($x))`,
     * skipping the `phel.core/not` dispatch. Registered as
     * bool-returning, so a surrounding `if` splices it into the test slot
     * instead of wrapping it in the truthy adapter.
     *
     * Eligibility lives on {@see NumericOperationSpecialization::notOverBoolOperand()}.
     */
    private function tryEmitNotOverBool(CallNode $node): bool
    {
        $operand = NumericOperationSpecialization::notOverBoolOperand($node);
        if (!$operand instanceof AbstractNode) {
            return false;
        }

        $loc = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr('(!(', $loc);
        $this->outputEmitter->emitNode($operand);
        $this->outputEmitter->emitStr('))', $loc);
        return true;
    }

    /**
     * `(not (= a b))` peephole over the typed-`=` specialiser:
     * emits `($a !== $b)` directly, skipping both `phel.core/not`
     * and the explicit `!(($a === $b))` wrapper.
     *
     * Eligibility lives on {@see NumericOperationSpecialization::notEqPeepholeInner()}.
     */
    private function tryEmitNotEqPeephole(CallNode $node): bool
    {
        $inner = NumericOperationSpecialization::notEqPeepholeInner($node);
        if (!$inner instanceof CallNode) {
            return false;
        }

        if ($this->tryEmitKeywordComparison($inner, isNegated: true)) {
            return true;
        }

        $args = $inner->getArguments();
        $loc = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr('(', $loc);
        $this->outputEmitter->emitNode($args[0]);
        $this->outputEmitter->emitStr(' !== ', $loc);
        $this->outputEmitter->emitNode($args[1]);
        $this->outputEmitter->emitStr(')', $loc);
        return true;
    }

    /**
     * Variadic (N>=3) numeric / ordering ops over tagged numeric locals.
     * `arith` ops chain as `($a + $b + $c)` (PHP is left-associative just
     * like Phel's variadic `+`/`*`); `compare` ops expand to a pairwise
     * `&&` chain `(($a < $b) && ($b < $c))` because PHP `<` does not
     * thread its result through the next comparison the way Phel does.
     *
     * Eligibility lives on {@see NumericOperationSpecialization::typedVariadicChain()}.
     */
    private function tryEmitTypedVariadicChain(CallNode $node): bool
    {
        $spec = NumericOperationSpecialization::typedVariadicChain($node);
        if ($spec === null) {
            return false;
        }

        $args = $node->getArguments();
        $loc = $node->getStartSourceLocation();
        $op = $spec['op'];
        $this->outputEmitter->emitStr('(', $loc);

        if ($spec['kind'] === 'arith') {
            $this->outputEmitter->emitNode($args[0]);
            for ($i = 1, $n = count($args); $i < $n; ++$i) {
                $this->outputEmitter->emitStr(' ' . $op . ' ', $loc);
                $this->outputEmitter->emitNode($args[$i]);
            }
        } else {
            for ($i = 0, $n = count($args) - 1; $i < $n; ++$i) {
                if ($i > 0) {
                    $this->outputEmitter->emitStr(' && ', $loc);
                }

                $this->outputEmitter->emitStr('(', $loc);
                $this->outputEmitter->emitNode($args[$i]);
                $this->outputEmitter->emitStr(' ' . $op . ' ', $loc);
                $this->outputEmitter->emitNode($args[$i + 1]);
                $this->outputEmitter->emitStr(')', $loc);
            }
        }

        $this->outputEmitter->emitStr(')', $loc);
        return true;
    }

    /**
     * Specialise two-arg `phel.core` arithmetic / comparison wrappers
     * to the native PHP binary op when both args are statically proven
     * primitive. The runtime defns route through `NumericOperations`
     * to handle `BigInt` / `Ratio` polymorphism; for primitive-typed
     * call sites that dispatch is wasted work and collapses to a
     * single PHP operator.
     *
     * Eligibility lives on {@see NumericOperationSpecialization::typedBinaryOpName()}.
     */
    private function tryEmitTypedBinaryOp(CallNode $node): bool
    {
        $op = NumericOperationSpecialization::typedBinaryOpName($node);
        if ($op === null) {
            return false;
        }

        if ($this->tryEmitKeywordComparison($node, isNegated: false)) {
            return true;
        }

        $args = $node->getArguments();
        $loc = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr('(', $loc);
        $this->outputEmitter->emitNode($args[0]);
        $this->outputEmitter->emitStr(' ' . $op . ' ', $loc);
        $this->outputEmitter->emitNode($args[1]);
        $this->outputEmitter->emitStr(')', $loc);
        return true;
    }

    /**
     * `(= x :a)` compares objects. A keyword out of `unserialize` can be another
     * object than the literal, so `equals()` decides once there is such a copy:
     *
     *     ($x === <:a> || (\Phel\Lang\Keyword::$hasCopies && <:a>->equals($x)))
     */
    private function tryEmitKeywordComparison(CallNode $node, bool $isNegated): bool
    {
        $value = NumericOperationSpecialization::comparedWithKeyword($node);
        if (!$value instanceof AbstractNode) {
            return false;
        }

        $args = $node->getArguments();
        $keyword = $this->outputEmitter->captureNodeAsExpression($args[0] === $value ? $args[1] : $args[0]);
        $repeated = RepeatedArgument::of($value, $this->outputEmitter);
        $this->outputEmitter->emitStr(
            sprintf(
                $isNegated ? '(%1$s !== %2$s && !(%4$s && %2$s->equals(%3$s)))' : '(%1$s === %2$s || (%4$s && %2$s->equals(%3$s)))',
                $repeated->first,
                $keyword,
                $repeated->again,
                self::HAS_COPIES,
            ),
            $node->getStartSourceLocation(),
        );

        return true;
    }

    /**
     * Strength-reduce `(** x 2)` on a tagged `int`/`float` local to a native
     * `($x * $x)`, sparing the `NumericOperations::power` call. Eligibility
     * (and why the two are interchangeable) lives in
     * {@see NumericOperationSpecialization::squaredBase()}.
     */
    private function tryEmitSquare(CallNode $node): bool
    {
        $base = NumericOperationSpecialization::squaredBase($node);
        if (!$base instanceof AbstractNode) {
            return false;
        }

        $loc = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr('(', $loc);
        $this->outputEmitter->emitNode($base);
        $this->outputEmitter->emitStr(' * ', $loc);
        $this->outputEmitter->emitNode($base);
        $this->outputEmitter->emitStr(')', $loc);
        return true;
    }
}

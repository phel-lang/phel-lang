<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpObjectCallNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PropertyOrConstantAccessNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Emitter\OutputEmitter\AssocConjSpecialization;
use Phel\Compiler\Domain\Emitter\OutputEmitter\CallSpecialization;
use Phel\Compiler\Domain\Emitter\OutputEmitter\FixedAritySlots;
use Phel\Compiler\Domain\Emitter\OutputEmitter\GlobalCallTarget;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\AssocConjCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\AssocInCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\AtomMethodCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\ConstructorCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\CoreFnCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\GetInCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\GuardedCoreCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\NilBooleanCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\NumericOperationCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\ReduceCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\SpecializedCallEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\TypedCollectionCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\TypedValueCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized\TypePredicateCallEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpStringEscape;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\AbstractFn;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

use function array_any;
use function array_filter;
use function assert;
use function count;
use function is_float;
use function is_int;
use function str_starts_with;

/**
 * @internal
 */
final readonly class CallEmitter implements NodeEmitterInterface
{
    /** @var list<SpecializedCallEmitterInterface> */
    private array $specializedEmitters;

    private GuardedCoreCallEmitter $guardedCoreCallEmitter;

    public function __construct(
        private OutputEmitterInterface $outputEmitter,
    ) {
        // Ordered chain of call-site specialisation families. Each family
        // returns false when its eligibility predicates do not match, so the
        // node falls through to the generic dispatch below. The predicates
        // across families are disjoint (distinct fn names, arities, and
        // analyser tags), so the order between families is not significant.
        $this->specializedEmitters = [
            new TypedValueCallEmitter($outputEmitter),
            new ConstructorCallEmitter($outputEmitter),
            new CoreFnCallEmitter($outputEmitter),
            new GetInCallEmitter($outputEmitter),
            new AssocInCallEmitter($outputEmitter),
            new NilBooleanCallEmitter($outputEmitter),
            new TypePredicateCallEmitter($outputEmitter),
            new AtomMethodCallEmitter($outputEmitter),
            new TypedCollectionCallEmitter($outputEmitter),
            new AssocConjCallEmitter($outputEmitter),
            new NumericOperationCallEmitter($outputEmitter),
            new ReduceCallEmitter($outputEmitter),
        ];

        // Not in the chain above: its lowering still calls the runtime fn on
        // the fallback path, so it runs after the call slot is known and
        // writes the callee the way the generic path does.
        $this->guardedCoreCallEmitter = new GuardedCoreCallEmitter(
            $outputEmitter,
            $this->emitGuardedFallbackCallee(...),
        );
    }

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof CallNode);

        $fnNode = $node->getFn();
        if ($fnNode instanceof PhpVarNode && $fnNode->getName() === '=&'
            && $node->getEnv()->isContext(NodeEnvironment::CONTEXT_RETURN)) {
            $this->emitReferenceAssignmentReturn($node, $fnNode);

            return;
        }

        $isYield = $fnNode instanceof PhpVarNode && $fnNode->getName() === 'yield';

        if (!$isYield) {
            $this->outputEmitter->emitContextPrefix($node->getEnv(), $node->getStartSourceLocation());
        }

        // A specialised call can lower to a #[NoDiscard] method such as
        // `->append()`; a discarded result then raises a PHP warning.
        if (!$fnNode instanceof PhpVarNode
            && $node->getEnv()->isContext(NodeEnvironment::CONTEXT_STATEMENT)
            && CallSpecialization::isSpecialized($node)
        ) {
            $this->outputEmitter->emitStr('(void) ', $node->getStartSourceLocation());
        }

        if ($fnNode instanceof PhpVarNode && $fnNode->isInfix()) {
            if ($fnNode->getName() === 'instanceof' && count($node->getArguments()) === 2) {
                $this->emitInstanceof($node);
            } else {
                $this->emitPhpVarNodeInfix($node, $fnNode);
            }
        } else {
            $this->emitPhpVarNode($node, $fnNode);
        }

        $this->outputEmitter->emitContextSuffix($node->getEnv(), $node->getStartSourceLocation());
    }

    private function emitReferenceAssignmentReturn(CallNode $node, PhpVarNode $fnNode): void
    {
        // PHP 8.6 OPcache pass 5 corrupts a directly returned reference assignment.
        $resultSym = Symbol::gen('__phel_reference_assignment_');
        $location = $node->getStartSourceLocation();
        $this->outputEmitter->emitPhpVariable($resultSym, $location);
        $this->outputEmitter->emitStr(' = ', $location);
        $this->emitPhpVarNodeInfix($node, $fnNode);
        $this->outputEmitter->emitLine(';', $location);
        $this->outputEmitter->emitStr('return ', $location);
        $this->outputEmitter->emitPhpVariable($resultSym, $location);
        $this->outputEmitter->emitContextSuffix($node->getEnv(), $location);
    }

    private function emitPhpVarNodeInfix(CallNode $node, PhpVarNode $fnNode): void
    {
        $this->outputEmitter->emitStr('(', $node->getStartSourceLocation());
        $arguments = $node->getArguments();
        $argumentCount = count($arguments);
        if ($argumentCount === 1 && $fnNode->getName() === '-') {
            // The space keeps `-` and a negative number from reading as `--`.
            $this->outputEmitter->emitStr('- ', $node->getStartSourceLocation());
        }

        foreach ($arguments as $i => $argument) {
            // PHP reads `-2 ** 2` as `-(2 ** 2)`.
            $isNegativeBase = $fnNode->getName() === '**' && $i < $argumentCount - 1 && $this->isNegativeNumber($argument);
            $this->outputEmitter->emitStr($isNegativeBase ? '(' : '');
            $this->emitInfixArgument($fnNode, $argument, $i);
            $this->outputEmitter->emitStr($isNegativeBase ? ')' : '');

            if ($i < $argumentCount - 1) {
                $this->outputEmitter->emitStr(' ' . $fnNode->getName() . ' ', $node->getStartSourceLocation());
            }
        }

        $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());
    }

    private function emitInstanceof(CallNode $node): void
    {
        $arguments = $node->getArguments();
        assert(count($arguments) === 2);
        [$value, $class] = $arguments;

        if ($class instanceof PhpClassNameNode) {
            $this->outputEmitter->emitStr('(', $node->getStartSourceLocation());
            $this->outputEmitter->emitNode($value);
            $this->outputEmitter->emitStr(' instanceof ', $node->getStartSourceLocation());
            $this->outputEmitter->emitStr($class->getAbsolutePhpName(), $class->getName()->getStartLocation());
            $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());
            return;
        }

        // Both args being local variables means re-emitting them is a
        // free, side-effect-free PHP variable reference, so we skip the
        // two-temp IIFE the generic path falls back to.
        if ($value instanceof LocalVarNode && $class instanceof LocalVarNode) {
            $this->outputEmitter->emitStr('(', $node->getStartSourceLocation());
            $this->outputEmitter->emitNode($value);
            $this->outputEmitter->emitStr(' instanceof ', $node->getStartSourceLocation());
            $this->outputEmitter->emitNode($class);
            $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());
            return;
        }

        $valueSym = Symbol::gen('__phel_instanceof_value_');
        $classSym = Symbol::gen('__phel_instanceof_class_');

        $this->outputEmitter->emitFnWrapPrefix($node->getEnv(), $node->getStartSourceLocation());

        $this->outputEmitter->emitPhpVariable($valueSym, $node->getStartSourceLocation());
        $this->outputEmitter->emitStr(' = ', $node->getStartSourceLocation());
        $this->outputEmitter->emitNode($value);
        $this->outputEmitter->emitLine(';', $node->getStartSourceLocation());

        $this->outputEmitter->emitPhpVariable($classSym, $node->getStartSourceLocation());
        $this->outputEmitter->emitStr(' = ', $node->getStartSourceLocation());
        $this->outputEmitter->emitNode($class);
        $this->outputEmitter->emitLine(';', $node->getStartSourceLocation());

        $this->outputEmitter->emitStr('return ', $node->getStartSourceLocation());
        $this->outputEmitter->emitPhpVariable($valueSym, $node->getStartSourceLocation());
        $this->outputEmitter->emitStr(' instanceof ', $node->getStartSourceLocation());
        $this->outputEmitter->emitPhpVariable($classSym, $node->getStartSourceLocation());
        $this->outputEmitter->emitStr(';', $node->getStartSourceLocation());

        $this->outputEmitter->emitFnWrapSuffix($node->getStartSourceLocation());
    }

    private function isNegativeNumber(AbstractNode $node): bool
    {
        $value = $node instanceof LiteralNode ? $node->getValue() : null;

        return (is_int($value) || is_float($value)) && str_starts_with((string) $value, '-');
    }

    private function emitInfixArgument(PhpVarNode $fnNode, AbstractNode $argument, int $index): void
    {
        if ($fnNode->getName() === 'instanceof' && $index === 1 && $argument instanceof PhpClassNameNode) {
            $this->outputEmitter->emitStr($argument->getAbsolutePhpName(), $argument->getName()->getStartLocation());
            return;
        }

        $this->outputEmitter->emitNode($argument);
    }

    private function emitPhpVarNode(CallNode $node, AbstractNode $fnNode): void
    {
        if ($fnNode instanceof PhpVarNode) {
            if ($fnNode->getName() === 'yield') {
                $this->emitYieldArguments($node, $fnNode);
                return;
            }

            $this->emitPhpFunctionName($fnNode);
            $this->emitFunctionArguments($node);
            return;
        }

        foreach ($this->specializedEmitters as $specializedEmitter) {
            if ($specializedEmitter->tryEmit($node)) {
                return;
            }
        }

        $useCallMethod = !$this->isSelfCall($node)
            && (GlobalCallTarget::isGlobalFnCall($node) || CallSpecialization::isTypedAFnLocal($node));

        if ($useCallMethod && $this->tryEmitAssocPairsShortcut($node)) {
            return;
        }

        if ($useCallMethod && $this->guardedCoreCallEmitter->tryEmit($node)) {
            return;
        }

        if ($useCallMethod && $this->isMultiArityArityShortcut($node)) {
            $this->emitArityShortcut($node);
            return;
        }

        $this->emitDynamicFunctionName($node);

        if ($useCallMethod) {
            $this->emitCallMethodArguments($node);
        } else {
            $this->emitFunctionArguments($node);
        }
    }

    /**
     * A call is eligible for the fixed-arity shortcut when the callee is a
     * multi-arity global fn and the argument count has a dedicated
     * `invokeArityN` slot. Only multi-arity targets are shortcut: their
     * `__invoke` dispatches on `func_num_args()` before it reaches the
     * per-arity method, a hop the slot skips. Single-arity fns already emit a lean positional
     * `__invoke`, so shortcutting them would only add overhead.
     *
     * A multi-arity def stamps a `max-arity` key, `nil` when one arity is
     * variadic. For a variadic one, the call count must hit one of its fixed
     * arities, or the inherited `invokeArityN` would only bounce back into
     * `__invoke`; {@see FixedAritySlots} answers that from the definition
     * the compiling process already holds. So does it for the `^:by-ref`
     * places, which a slot does not have.
     */
    private function isMultiArityArityShortcut(CallNode $node): bool
    {
        $fn = $node->getFn();
        if (!$fn instanceof GlobalVarNode) {
            return false;
        }

        $argCount = count($node->getArguments());
        if ($argCount > AbstractFn::MAX_ARITY_SLOT) {
            return false;
        }

        $meta = $fn->getMeta();
        $maxArity = Keyword::create('max-arity');
        if (!$meta->contains('max-arity') && !$meta->contains($maxArity)) {
            return false;
        }

        $ns = $this->outputEmitter->mungeEncodeRegistryKey($fn->getNamespace());
        $name = $fn->getName()->getName();
        $references = FixedAritySlots::referencePositions($ns, $name);
        if ($references !== []) {
            return $this->hasOnlyValuesAt($references, $node->getArguments());
        }

        // Only with a build-mode cache slot does this save a registry lookup.
        return $this->outputEmitter->callSlotFor($node) !== null
            && (($meta->find('max-arity') ?? $meta->find($maxArity)) !== null
                || FixedAritySlots::declares($ns, $name, $argCount));
    }

    /**
     * PHP refuses a value for a reference. No variable is there for a write to
     * reach, so such a call takes the slot, which has no references.
     *
     * @param non-empty-list<int> $references
     * @param list<AbstractNode>  $arguments
     */
    private function hasOnlyValuesAt(array $references, array $arguments): bool
    {
        $taken = array_filter($references, static fn(int $position): bool => isset($arguments[$position]));

        return $taken !== [] && !array_any($taken, fn(int $position): bool => $this->isPhpVariable($arguments[$position]));
    }

    private function isPhpVariable(AbstractNode $node): bool
    {
        if (!$node instanceof PhpObjectCallNode) {
            return $node instanceof LocalVarNode;
        }

        $member = $node->getCallExpr();

        return $member instanceof PropertyOrConstantAccessNode
            && (!$node->isStatic() || str_starts_with($member->getName()->getName(), '$'));
    }

    /**
     * Writes the callee of a guarded call's runtime fallback and returns the
     * method to call on it: the fixed arity where the shortcut applies, so a
     * float or a `BigInt` that fails the guard pays no `__invoke` packing.
     */
    private function emitGuardedFallbackCallee(CallNode $node): string
    {
        if ($this->isMultiArityArityShortcut($node)) {
            $this->emitFnSlotCallee($node);
            return 'invokeArity' . count($node->getArguments());
        }

        $this->emitDynamicFunctionName($node);
        return '__invoke';
    }

    /**
     * Emits `($__phel_call_N ??= \\Phel::fnSlot(ns, name))->invokeArityN(args)`.
     * The slot holds an `AbstractFn` whatever the global is (a closure it was
     * redefined to comes wrapped), so the call needs no guard and the callee
     * and the arguments are written once. They used to be written in both
     * arms of an `instanceof` ternary, which doubled the code at every nested
     * level (#3354).
     */
    private function emitArityShortcut(CallNode $node): void
    {
        $loc = $node->getStartSourceLocation();
        $arity = count($node->getArguments());

        $this->emitFnSlotCallee($node);
        $this->outputEmitter->emitStr('->invokeArity' . $arity . '(', $loc);
        $this->outputEmitter->emitArgList($node->getArguments(), $loc);
        $this->outputEmitter->emitStr(')', $loc);
    }

    /**
     * `(assoc m k1 v1 k2 v2 …)` with every pair written at the call site
     * becomes one three-argument step per pair, `assoc(assoc(m, k1, v1), k2,
     * v2)`, which skips the rest argument, the parity check and the
     * `assoc-pair` loop of the variadic arity (#3317). `assoc!` splits the
     * same way (#3318).
     *
     * Every argument is still evaluated once and left to right. Each step
     * runs before the next pair is evaluated rather than after all of them,
     * which only shows when a step throws on a target `assoc` rejects.
     */
    private function tryEmitAssocPairsShortcut(CallNode $node): bool
    {
        $pairs = AssocConjSpecialization::literalAssocPairs($node);
        if ($pairs === null) {
            return false;
        }

        if ($this->outputEmitter->callSlotFor($node) === null) {
            $this->emitAssocPairSteps($node, $pairs, '__invoke');
            return true;
        }

        // With a slot, the steps go through `invokeArity3` on the
        // `AbstractFn` the slot holds, as {@see self::emitArityShortcut()}
        // does.
        $this->emitAssocPairSteps($node, $pairs, 'invokeArity3', true);

        return true;
    }

    /**
     * @param list<list<AbstractNode>> $pairs
     */
    private function emitAssocPairSteps(CallNode $node, array $pairs, string $method, bool $viaFnSlot = false): void
    {
        $loc = $node->getStartSourceLocation();

        for ($i = count($pairs); $i > 0; --$i) {
            if ($viaFnSlot) {
                $this->emitFnSlotCallee($node);
            } else {
                $this->emitDynamicFunctionName($node);
            }

            $this->outputEmitter->emitStr('->' . $method . '(', $loc);
        }

        $this->outputEmitter->emitNode($node->getArguments()[0]);

        foreach ($pairs as $pair) {
            $this->outputEmitter->emitStr(', ', $loc);
            $this->outputEmitter->emitArgList($pair, $loc);
            $this->outputEmitter->emitStr(')', $loc);
        }
    }

    private function emitPhpFunctionName(PhpVarNode $fnNode): void
    {
        $name = $fnNode->getAbsoluteName();

        if ($name === 'echo') {
            $name = 'print';
        }

        $this->outputEmitter->emitStr($name, $fnNode->getStartSourceLocation());
    }

    private function emitYieldArguments(CallNode $node, PhpVarNode $fnNode): void
    {
        $this->outputEmitter->emitStr('yield', $fnNode->getStartSourceLocation());

        $args = $node->getArguments();
        $argsCount = count($args);
        if ($argsCount > 0) {
            $this->outputEmitter->emitStr(' ', $fnNode->getStartSourceLocation());
            $this->outputEmitter->emitNode($args[0]);

            if ($argsCount === 2) {
                $this->outputEmitter->emitStr(' => ', $fnNode->getStartSourceLocation());
                $this->outputEmitter->emitNode($args[1]);
            }
        }
    }

    private function emitDynamicFunctionName(CallNode $node): void
    {
        if ($this->isSelfCall($node)) {
            $this->outputEmitter->emitStr('$this', $node->getStartSourceLocation());
            return;
        }

        $fn = $node->getFn();
        $slot = $this->outputEmitter->callSlotFor($node);

        if ($slot !== null && $fn instanceof GlobalVarNode) {
            $this->emitCachedGlobalFn($node, $fn, $slot);
            return;
        }

        $this->outputEmitter->emitStr('(', $node->getStartSourceLocation());
        $this->outputEmitter->emitNode($fn);
        $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());
    }

    /**
     * Emit the build-mode call-site cache for `$node`. After the first
     * dispatch, `$__phel_call_N` holds the resolved `AbstractFn` and
     * subsequent calls in this fn body skip the registry lookup entirely.
     */
    private function emitCachedGlobalFn(CallNode $node, GlobalVarNode $fn, int $slot): void
    {
        $loc = $node->getStartSourceLocation();
        $ns = PhpStringEscape::doubleQuoted($this->outputEmitter->mungeEncodeRegistryKey($fn->getNamespace()));
        $name = PhpStringEscape::doubleQuoted($fn->getName()->getName());

        $this->outputEmitter->emitStr(
            '($__phel_call_' . $slot . ' ??= \\' . Phel::class . '::getDefinition("' . $ns . '", "' . $name . '"))',
            $loc,
        );
    }

    /**
     * The build-mode slot of a fixed-arity call site, filled through
     * `\\Phel::fnSlot()` so it always holds an `AbstractFn`. Only called when
     * the call has a slot and a global callee.
     */
    private function emitFnSlotCallee(CallNode $node): void
    {
        $fn = $node->getFn();
        $slot = $this->outputEmitter->callSlotFor($node);
        assert($fn instanceof GlobalVarNode);

        $ns = PhpStringEscape::doubleQuoted($this->outputEmitter->mungeEncodeRegistryKey($fn->getNamespace()));
        $name = PhpStringEscape::doubleQuoted($fn->getName()->getName());

        $lookup = '\\' . Phel::class . '::fnSlot("' . $ns . '", "' . $name . '")';
        $this->outputEmitter->emitStr(
            $slot === null ? $lookup : '($__phel_call_' . $slot . ' ??= ' . $lookup . ')',
            $node->getStartSourceLocation(),
        );
    }

    /**
     * A call is a self-call when the callee resolves to the same global fn
     * whose body we are currently emitting. In that case `$this` already
     * references the AbstractFn instance, so we skip the registry lookup.
     *
     * Detection lives in {@see GlobalCallTarget::isSelfCall()} so the
     * call-site cache scanner and the emitter stay aligned. Memoised defs
     * deliberately leave boundTo unset in `DefSymbol`, so self recursion
     * routes through the registry (and therefore the memo wrapper) rather
     * than `$this`.
     */
    private function isSelfCall(CallNode $node): bool
    {
        $fn = $node->getFn();
        return $fn instanceof GlobalVarNode
            && GlobalCallTarget::isSelfCall($fn, $node);
    }

    private function emitFunctionArguments(CallNode $node): void
    {
        $this->outputEmitter->emitStr('(', $node->getStartSourceLocation());
        $this->outputEmitter->emitArgList(
            $node->getArguments(),
            $node->getStartSourceLocation(),
        );
        $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());
    }

    /**
     * Emits `->__invoke(...)` rather than `->call(...)`: a direct method
     * call on `__invoke` is *not* magic dispatch (magic only fires on the
     * `$obj($args)` syntax), and it preserves the subclass's positional
     * `__invoke` signature, avoiding the variadic-spread cost that the
     * `call(...)` forwarder would introduce on every fn call.
     */
    private function emitCallMethodArguments(CallNode $node): void
    {
        $loc = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr('->__invoke(', $loc);
        $this->outputEmitter->emitArgList($node->getArguments(), $loc);
        $this->outputEmitter->emitStr(')', $loc);
    }
}

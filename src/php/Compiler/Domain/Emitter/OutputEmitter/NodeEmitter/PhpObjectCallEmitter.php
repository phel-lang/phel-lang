<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MethodCallNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpNamedArgNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpNewNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpObjectCallNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpRefNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PropertyOrConstantAccessNode;
use Phel\Compiler\Domain\Analyzer\Ast\ReifyNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Emitter\OutputEmitter\ByRefLocalCollector;
use Phel\Compiler\Domain\Emitter\OutputEmitter\ContextualWrapEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeChildren;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpObjectCallDispatch;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpObjectCallDispatchResolver;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use RuntimeException;

use function array_any;
use function array_keys;
use function array_values;
use function assert;
use function count;
use function ksort;

/**
 * @internal
 */
final readonly class PhpObjectCallEmitter implements NodeEmitterInterface
{
    private PhpObjectCallDispatchResolver $dispatchResolver;

    public function __construct(
        private OutputEmitterInterface $outputEmitter,
    ) {
        $this->dispatchResolver = new PhpObjectCallDispatchResolver();
    }

    public function emit(AbstractNode $node): void
    {
        assert($node instanceof PhpObjectCallNode);

        $targetExpr = $node->getTargetExpr();

        // A `PhpClassNameNode` target is an inherently static `Class::m(...)`
        // call; like the legacy fast path, it never needed value isolation, so
        // it always emits inline without a temp or an IIFE.
        if ($targetExpr instanceof PhpClassNameNode) {
            $this->emitSimpleTarget($node);

            return;
        }

        // An instance call whose method receives a bare local argument relies
        // on the IIFE's by-value `use($local)` capture as a copy barrier: a
        // by-reference PHP parameter must not write back into the Phel binding
        // (only `(php/ref local)` opts into that). Keep the IIFE in that case,
        // in every context.
        if ($this->hasByValueLocalArg($node)) {
            $this->emitForcedWrappedTarget($node);

            return;
        }

        if ($targetExpr instanceof LocalVarNode && !$this->spilledArgTakesReference($node)) {
            $this->emitSimpleTarget($node);

            return;
        }

        $this->emitComputedTarget($node);
    }

    /**
     * Simple target (`LocalVarNode` / `PhpClassNameNode`): no temp var and no
     * IIFE in any context. Emits `(<target><fn><call>)` directly.
     */
    private function emitSimpleTarget(PhpObjectCallNode $node): void
    {
        $this->outputEmitter->emitContextPrefix($node->getEnv(), $node->getStartSourceLocation());

        $this->outputEmitter->emitStr('(', $node->getStartSourceLocation());

        $temps = [];
        if ($this->dispatchResolver->resolve($node) === PhpObjectCallDispatch::Runtime) {
            $temps = $this->emitRuntimeDispatch($node, fn(): null => $this->emitTarget($node));
        } else {
            $this->emitTarget($node);
            $this->outputEmitter->emitStr($this->fnCode($node), $node->getStartSourceLocation());
            $this->emitCall($node);
        }

        $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());

        $this->outputEmitter->emitContextSuffix($node->getEnv(), $node->getStartSourceLocation());
        $this->emitReleaseTemps($node, $temps);
    }

    /**
     * Computed target: a `target_` temp guarantees exactly-once target
     * evaluation. The shared kernel wraps it in an IIFE only in expression
     * context (where a `return` is needed); in statement/return context it
     * emits plain statements.
     */
    private function emitComputedTarget(PhpObjectCallNode $node): void
    {
        $targetSym = Symbol::gen('target_');
        $temps = [];

        new ContextualWrapEmitter($this->outputEmitter)->emit(
            $node,
            function () use ($node, $targetSym): void {
                $this->emitTempAssignment($node, $targetSym);
            },
            function () use ($node, $targetSym, &$temps): void {
                $temps = $this->emitTargetCall($node, $targetSym);
            },
        );

        $this->emitReleaseTemps($node, $temps);
    }

    /**
     * Forced IIFE: the by-value `use($local)` capture is a copy barrier that
     * must hold in every context, so the closure is emitted regardless of
     * whether the result is consumed.
     */
    private function emitForcedWrappedTarget(PhpObjectCallNode $node): void
    {
        $this->outputEmitter->emitContextPrefix($node->getEnv(), $node->getStartSourceLocation());

        $this->outputEmitter->emitFnWrapPrefix(
            $node->getEnv(),
            $node->getStartSourceLocation(),
            new ByRefLocalCollector()->collect($node),
        );

        $targetSym = Symbol::gen('target_');
        $this->emitTempAssignment($node, $targetSym);

        $this->outputEmitter->emitStr('return ', $node->getStartSourceLocation());
        $this->emitTargetCall($node, $targetSym);
        $this->outputEmitter->emitStr(';', $node->getStartSourceLocation());

        $this->outputEmitter->emitFnWrapSuffix($node->getStartSourceLocation());

        $this->outputEmitter->emitContextSuffix($node->getEnv(), $node->getStartSourceLocation());
    }

    private function emitTempAssignment(PhpObjectCallNode $node, Symbol $targetSym): void
    {
        $this->outputEmitter->emitPhpVariable($targetSym, $node->getStartSourceLocation());
        $this->outputEmitter->emitStr(' = ', $node->getStartSourceLocation());
        $this->emitTarget($node);
        $this->outputEmitter->emitLine(';', $node->getStartSourceLocation());
    }

    /**
     * @return list<Symbol>
     */
    private function emitTargetCall(PhpObjectCallNode $node, Symbol $targetSym): array
    {
        $emitTarget = fn(): null => $this->outputEmitter->emitPhpVariable($targetSym, $node->getStartSourceLocation());

        if ($this->dispatchResolver->resolve($node) === PhpObjectCallDispatch::Runtime) {
            return $this->emitRuntimeDispatch($node, $emitTarget);
        }

        $emitTarget();
        $this->outputEmitter->emitStr($this->fnCode($node), $node->getStartSourceLocation());
        $this->emitCall($node);

        return [];
    }

    /**
     * `is_string($t) ? $t::m(...) : $t->m(...)`, for a receiver the analyzer
     * could not classify. Measured at +7.8% on the object path without OPcache
     * and inside noise with OPcache + JIT, which is why this is a ternary rather
     * than a callable array (`[$t, 'm'](...)`, +179% even under JIT) or a helper
     * call. `$emitTarget` is only ever a local or a `target_` temp, so emitting
     * it three times cannot duplicate a side effect.
     *
     * Both arms take the argument list, so an argument is first assigned to a
     * temporary in the condition, in source order, unless
     * {@see self::spillPositions} reads it in place: written once, it keeps
     * nested method calls from doubling the emitted code per level. The
     * arguments therefore run before PHP resolves the method.
     *
     * @param callable(): null $emitTarget
     *
     * @return list<Symbol> the temporaries, for the caller to release
     */
    private function emitRuntimeDispatch(PhpObjectCallNode $node, callable $emitTarget): array
    {
        $location = $node->getStartSourceLocation();
        $args = $this->methodArgs($node);
        $spills = $this->spillArgs($args);

        foreach ($spills as $i => $temp) {
            $this->outputEmitter->emitStr('((', $location);
            $this->outputEmitter->emitPhpVariable($temp, $location);
            $this->outputEmitter->emitStr(' = ', $location);
            $this->outputEmitter->emitNode($this->argValue($args[$i]));
            $this->outputEmitter->emitStr(') || true) && ', $location);
        }

        $this->outputEmitter->emitStr('is_string(', $location);
        $emitTarget();
        $this->outputEmitter->emitStr(') ? ', $location);

        $emitTarget();
        $this->outputEmitter->emitStr('::', $location);
        $this->emitCall($node, $spills);

        $this->outputEmitter->emitStr(' : ', $location);

        $emitTarget();
        $this->outputEmitter->emitStr('->', $location);
        $this->emitCall($node, $spills);

        return array_values($spills);
    }

    /**
     * A temporary would otherwise keep the argument alive until the function
     * returns, delaying its destructor past the statements that follow. In
     * expression position it still does: there is no statement to put the
     * `unset` in.
     *
     * @param list<Symbol> $temps
     */
    private function emitReleaseTemps(PhpObjectCallNode $node, array $temps): void
    {
        if ($temps === [] || !$node->getEnv()->isContext(NodeEnvironment::CONTEXT_STATEMENT)) {
            return;
        }

        $location = $node->getStartSourceLocation();
        $this->outputEmitter->emitStr(' unset(', $location);
        foreach ($temps as $i => $temp) {
            if ($i > 0) {
                $this->outputEmitter->emitStr(', ', $location);
            }

            $this->outputEmitter->emitPhpVariable($temp, $location);
        }

        $this->outputEmitter->emitStr(');', $location);
    }

    /**
     * @param list<AbstractNode> $args
     *
     * @return array<int, Symbol> temporaries keyed by argument position
     */
    private function spillArgs(array $args): array
    {
        $positions = $this->spillPositions($args);
        ksort($positions);

        $spills = [];
        foreach (array_keys($positions) as $i) {
            $spills[$i] = Symbol::gen('__phel_guard_');
        }

        return $spills;
    }

    /**
     * Positions whose argument is assigned to a temporary before the call.
     * Every other argument is read in place inside both arms, after the
     * temporaries, so it must read the same value it would have read in its
     * own turn: a local unless a later temporary may rebind it (see
     * {@see self::mayRebindLocal}), a property or constant on a local or class name unless any
     * later temporary runs code at all. Read in place, a property still binds
     * to a by-reference parameter.
     *
     * @param list<AbstractNode> $args
     *
     * @return array<int, true>
     */
    private function spillPositions(array $args): array
    {
        $positions = [];
        $laterSpill = false;
        $laterRef = false;
        for ($i = count($args) - 1; $i >= 0; --$i) {
            $value = $this->argValue($args[$i]);
            if ($this->isReadInPlace($value, $laterSpill, $laterRef)) {
                continue;
            }

            $positions[$i] = true;
            $laterSpill = true;
            $laterRef = $laterRef || $this->mayRebindLocal($value);
        }

        return $positions;
    }

    private function isReadInPlace(AbstractNode $value, bool $laterSpill, bool $laterRef): bool
    {
        if ($value instanceof LiteralNode || $value instanceof PhpRefNode) {
            return true;
        }

        if ($value instanceof LocalVarNode) {
            return !$laterRef;
        }

        return !$laterSpill && $this->isMemberRead($value);
    }

    private function isMemberRead(AbstractNode $value): bool
    {
        return $value instanceof PhpObjectCallNode
            && $value->getCallExpr() instanceof PropertyOrConstantAccessNode
            && ($value->getTargetExpr() instanceof LocalVarNode || $value->getTargetExpr() instanceof PhpClassNameNode);
    }

    /**
     * A spilled argument runs before the runtime dispatch reads a local
     * receiver, so one that may write a local through `php/ref` needs the
     * receiver captured in a `target_` temp first.
     */
    private function spilledArgTakesReference(PhpObjectCallNode $node): bool
    {
        if ($this->dispatchResolver->resolve($node) !== PhpObjectCallDispatch::Runtime) {
            return false;
        }

        $args = $this->methodArgs($node);

        return array_any(array_keys($this->spillPositions($args)), fn(int $i): bool => $this->mayRebindLocal($this->argValue($args[$i])));
    }

    /**
     * Whether evaluating the node may assign an enclosing local: through
     * `php/ref`, or by passing a bare local to a PHP function, constructor or
     * static method, whose parameter may be by-reference. An instance call
     * passes locals through its copy barrier and a nested fn captures by
     * value, so neither can.
     */
    private function mayRebindLocal(AbstractNode $node): bool
    {
        if ($node instanceof PhpRefNode) {
            return true;
        }

        if ($node instanceof FnNode || $node instanceof MultiFnNode || $node instanceof ReifyNode) {
            return false;
        }

        if ($this->passesBareLocalToPhp($node)) {
            return true;
        }

        return array_any(NodeChildren::of($node) ?? [], fn(AbstractNode $child): bool => $this->mayRebindLocal($child));
    }

    private function passesBareLocalToPhp(AbstractNode $node): bool
    {
        $args = match (true) {
            $node instanceof CallNode && $node->getFn() instanceof PhpVarNode => $node->getArguments(),
            $node instanceof PhpNewNode => $node->getArgs(),
            $node instanceof PhpObjectCallNode && $node->getTargetExpr() instanceof PhpClassNameNode => $this->methodArgs($node),
            default => [],
        };

        return array_any($args, fn(AbstractNode $arg): bool => $this->argValue($arg) instanceof LocalVarNode);
    }

    /**
     * @return list<AbstractNode>
     */
    private function methodArgs(PhpObjectCallNode $node): array
    {
        $callExpr = $node->getCallExpr();

        return $callExpr instanceof MethodCallNode ? $callExpr->getArgs() : [];
    }

    private function argValue(AbstractNode $arg): AbstractNode
    {
        return $arg instanceof PhpNamedArgNode ? $arg->getValueExpr() : $arg;
    }

    private function emitTarget(PhpObjectCallNode $node): void
    {
        $targetExpr = $node->getTargetExpr();

        if ($targetExpr instanceof PhpClassNameNode) {
            $this->outputEmitter->emitStr(
                $targetExpr->getAbsolutePhpName(),
                $targetExpr->getName()->getStartLocation(),
            );

            return;
        }

        $this->outputEmitter->emitNode($targetExpr);
    }

    /**
     * @param array<int, Symbol> $spills
     */
    private function emitCall(PhpObjectCallNode $node, array $spills = []): void
    {
        $callExpr = $node->getCallExpr();

        if ($callExpr instanceof MethodCallNode) {
            $location = $node->getStartSourceLocation();
            $this->outputEmitter->emitStr($callExpr->getFn()->getName(), $callExpr->getFn()->getStartLocation());
            $this->outputEmitter->emitStr('(', $location);
            if ($spills === []) {
                $this->outputEmitter->emitArgList($callExpr->getArgs(), $location);
            } else {
                $this->emitSpilledArgList($callExpr->getArgs(), $spills, $location);
            }

            $this->outputEmitter->emitStr(')', $location);
        } elseif ($callExpr instanceof PropertyOrConstantAccessNode) {
            $this->outputEmitter->emitStr($callExpr->getName()->getName(), $callExpr->getName()->getStartLocation());
        } else {
            throw new RuntimeException('Not supported ' . $callExpr::class);
        }
    }

    /**
     * @param list<AbstractNode> $args
     * @param array<int, Symbol> $spills
     */
    private function emitSpilledArgList(array $args, array $spills, ?SourceLocation $location): void
    {
        foreach ($args as $i => $arg) {
            if ($i > 0) {
                $this->outputEmitter->emitStr(', ', $location);
            }

            if (!isset($spills[$i])) {
                $this->outputEmitter->emitNode($arg);
                continue;
            }

            if ($arg instanceof PhpNamedArgNode) {
                $this->outputEmitter->emitStr($arg->getName() . ': ', $arg->getStartSourceLocation());
            }

            $this->outputEmitter->emitPhpVariable($spills[$i], $location);
        }
    }

    /**
     * Whether the call passes a bare local variable as a top-level method
     * argument. PHP binds a by-reference parameter only to a variable handed
     * in directly (`$obj->m($x)`), so only a top-level `LocalVarNode` (or a
     * named argument wrapping one) can leak a write back into a Phel binding.
     * Such args need the IIFE's by-value `use(...)` copy barrier; `php/ref`
     * args (a `PhpRefNode`) opt into the write-back and are excluded.
     */
    private function hasByValueLocalArg(PhpObjectCallNode $node): bool
    {
        $callExpr = $node->getCallExpr();
        if (!$callExpr instanceof MethodCallNode) {
            return false;
        }

        foreach ($callExpr->getArgs() as $arg) {
            if ($arg instanceof PhpNamedArgNode) {
                $arg = $arg->getValueExpr();
            }

            if ($arg instanceof LocalVarNode) {
                return true;
            }
        }

        return false;
    }

    private function fnCode(PhpObjectCallNode $node): string
    {
        return $this->dispatchResolver->resolve($node) === PhpObjectCallDispatch::StaticClass ? '::' : '->';
    }
}

<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MethodCallNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpNamedArgNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpObjectCallNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpRefNode;
use Phel\Compiler\Domain\Analyzer\Ast\PropertyOrConstantAccessNode;
use Phel\Compiler\Domain\Emitter\OutputEmitter\ByRefLocalCollector;
use Phel\Compiler\Domain\Emitter\OutputEmitter\ContextualWrapEmitter;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitterInterface;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpObjectCallDispatch;
use Phel\Compiler\Domain\Emitter\OutputEmitter\PhpObjectCallDispatchResolver;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use RuntimeException;

use function assert;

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
        if ($this->dispatchResolver->resolve($node) === PhpObjectCallDispatch::Runtime) {
            $this->emitRuntimeDispatch($node, fn(): null => $this->emitTarget($node));
        } else {
            $this->emitTarget($node);
            $this->outputEmitter->emitStr($this->fnCode($node), $node->getStartSourceLocation());
            $this->emitCall($node);
        }

        $this->outputEmitter->emitStr(')', $node->getStartSourceLocation());

        $this->outputEmitter->emitContextSuffix($node->getEnv(), $node->getStartSourceLocation());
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

        new ContextualWrapEmitter($this->outputEmitter)->emit(
            $node,
            function () use ($node, $targetSym): void {
                $this->emitTempAssignment($node, $targetSym);
            },
            function () use ($node, $targetSym): void {
                $this->emitTargetCall($node, $targetSym);
            },
        );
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

    private function emitTargetCall(PhpObjectCallNode $node, Symbol $targetSym): void
    {
        $emitTarget = fn(): null => $this->outputEmitter->emitPhpVariable($targetSym, $node->getStartSourceLocation());

        if ($this->dispatchResolver->resolve($node) === PhpObjectCallDispatch::Runtime) {
            $this->emitRuntimeDispatch($node, $emitTarget);

            return;
        }

        $emitTarget();
        $this->outputEmitter->emitStr($this->fnCode($node), $node->getStartSourceLocation());
        $this->emitCall($node);
    }

    /**
     * `is_string($t) ? $t::m(...) : $t->m(...)`, for a receiver the analyzer
     * could not classify. Measured at +7.8% on the object path without OPcache
     * and inside noise with OPcache + JIT, which is why this is a ternary rather
     * than a callable array (`[$t, 'm'](...)`, +179% even under JIT) or a helper
     * call. `$emitTarget` is only ever a local or a `target_` temp, so emitting
     * it three times cannot duplicate a side effect.
     *
     * Both arms take the argument list, so an argument other than a local, a
     * literal or a `php/ref` is first assigned to a temporary in the condition,
     * in source order: written once, it keeps nested method calls from doubling
     * the emitted code per level.
     *
     * @param callable(): null $emitTarget
     */
    private function emitRuntimeDispatch(PhpObjectCallNode $node, callable $emitTarget): void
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
    }

    /**
     * @param list<AbstractNode> $args
     *
     * @return array<int, Symbol> temporaries keyed by argument position
     */
    private function spillArgs(array $args): array
    {
        $spills = [];
        foreach ($args as $i => $arg) {
            if (!$this->isReadInPlace($this->argValue($arg))) {
                $spills[$i] = Symbol::gen('__phel_guard_');
            }
        }

        return $spills;
    }

    private function isReadInPlace(AbstractNode $value): bool
    {
        return $value instanceof LocalVarNode || $value instanceof LiteralNode || $value instanceof PhpRefNode;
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
        $collector = new ByRefLocalCollector();
        foreach ($args as $arg) {
            $value = $this->argValue($arg);
            if (!$this->isReadInPlace($value) && $collector->collect($value) !== []) {
                return true;
            }
        }

        return false;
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

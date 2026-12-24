<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\BindingNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\IfNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurNode;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\ThrowNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\PhpFunctionReturnTypes;
use Phel\Compiler\Domain\Emitter\OutputEmitter\ByRefLocalCollector;
use Phel\Compiler\Domain\Emitter\OutputEmitter\YieldDetector;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\CompilerConstants;
use Phel\Shared\TagResolver;

use function array_diff_key;
use function array_flip;
use function array_map;
use function count;
use function in_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * Conservative tail-position type inference for `fn` bodies. Walks the
 * body's tail expression looking for a primitive PHP operator on
 * already-typed locals or scalar literals, or a bare pass-through of an
 * already-typed local, and surfaces the implied PHP type so the emitter
 * can stamp it on the compiled signature.
 *
 * Inference is intentionally narrow: any non-recognized node, an
 * untyped local, or a branch disagreement returns `null`, leaving the
 * fn's return type unset. Explicit `:tag` declarations on the param
 * vector or the def name take precedence; this class only fills the
 * gap when no `:tag` is present.
 *
 * @internal
 */
final class ReturnTypeInferrer
{
    /**
     * Metadata key on a binding symbol the compiler synthesised as plumbing,
     * such as the vector test and indexed reads of a sequential pattern
     * (#3356). Its init is not the user's code, so an operator in it never
     * trips `sawOperator`, and the local stays untyped so a later read of it
     * does not either. Only mark a binding whose init holds no user form.
     */
    public const string SYNTHETIC_BINDING = 'phel/synthetic-binding';

    /**
     * Sentinel for nodes that do not produce a runtime value (`recur`,
     * `throw`). Used to merge `if` branches where one side is bottom
     * and the other yields a concrete type.
     */
    private const string BOTTOM = '@bottom';

    /** @var array<string, string> */
    private const array COMPARISON_OPS = [
        '<' => 'bool', '>' => 'bool', '<=' => 'bool', '>=' => 'bool',
        '==' => 'bool', '===' => 'bool', '!=' => 'bool', '!==' => 'bool',
        '<=>' => 'int', 'instanceof' => 'bool',
    ];

    /** @var array<string, true> */
    private const array NUMERIC_OPS = [
        '+' => true, '-' => true, '*' => true, '/' => true, '%' => true,
        '**' => true, '<<' => true, '>>' => true, '|' => true, '&' => true, '^' => true,
    ];

    /**
     * Rooted, with a leading backslash. A generated file declares its own
     * `namespace`, and an unrooted `Phel\Lang\...` in a return type resolves
     * against it: PHP then raises
     * `Return value must be of type <ns>\Phel\Lang\...`. Same reason
     * {@see TagResolver::rootClassReferences()} roots a dotted
     * tag; these carry no dot, so they must arrive rooted.
     */
    private const string ROOTED_PERSISTENTVECTORINTERFACE = '\\' . PersistentVectorInterface::class;

    private const string ROOTED_PERSISTENTMAPINTERFACE = '\\' . PersistentMapInterface::class;

    private const string ROOTED_PERSISTENTHASHSETINTERFACE = '\\' . PersistentHashSetInterface::class;

    private const string ROOTED_PERSISTENTLISTINTERFACE = '\\' . PersistentListInterface::class;

    /**
     * Same table {@see BindingTypeInferrer}
     * and `ConstructorSpecialization` use: each name has exactly one meaning,
     * so a tail call to one fixes the return type without reading arguments.
     *
     * @var array<string, string>
     */
    private const array CORE_CONSTRUCTORS = [
        'vector' => self::ROOTED_PERSISTENTVECTORINTERFACE,
        'list' => self::ROOTED_PERSISTENTLISTINTERFACE,
        'hash-map' => self::ROOTED_PERSISTENTMAPINTERFACE,
        'array-map' => self::ROOTED_PERSISTENTMAPINTERFACE,
    ];

    /**
     * Set when a walk finds evidence the return type is knowable: a
     * primitive PHP operator, or a tail that passes an already-typed
     * local straight through ({@see inferLocalVar}). Only then does the
     * function publish an inferred type. A bare literal tail leaves it
     * unset so the emitter does not synthesize an annotation from a value
     * the user never tied to a declared type.
     */
    private bool $sawOperator = false;

    /** @var array<string, int> locals whose value PHP can replace by one of another type */
    private array $replaceable = [];

    private ?string $selfNamespace = null;

    private ?string $selfName = null;

    /**
     * `$selfNamespace` / `$selfName` short-circuit `:tag` lookup for the
     * def currently being analyzed. The runtime registry can still hold
     * a `:tag` from a previous compile/eval of the same name; treating
     * any self-referencing call as untagged keeps a redefinition from
     * inheriting that stale signal.
     *
     * A body that yields in its own frame makes the fn a PHP generator: the
     * call returns a `Generator` whatever the tail evaluates to, and any other
     * declared return type is a compile error (#3365). Such a fn gets none.
     *
     * @param list<Symbol> $params
     *
     * @psalm-suppress RedundantCondition `inferNode` mutates `sawOperator`
     */
    public function infer(
        AbstractNode $body,
        array $params,
        bool $isVariadic = false,
        ?string $selfNamespace = null,
        ?string $selfName = null,
    ): ?string {
        if (new YieldDetector(failClosed: false)->containsYield($body)) {
            return null;
        }

        $this->replaceable = array_flip(new ByRefLocalCollector()->collect($body));
        $paramTypes = array_diff_key($this->collectParamTypes($params, $isVariadic), $this->replaceable);
        $paramTypes = new BindingTypeInferrer()->stableRecurTypes($body, $params, $paramTypes);

        $this->sawOperator = false;
        $this->selfNamespace = $selfNamespace;
        $this->selfName = $selfName;
        $type = $this->inferNode($body, $paramTypes);

        if (!$this->sawOperator) {
            return null;
        }

        return $type === self::BOTTOM ? null : $type;
    }

    /**
     * The variadic tail's `:tag` describes the element type, not the
     * value bound in the body (which is a Phel `Vector`). Skip it so
     * the inferrer does not see a fake int/string local where the
     * runtime actually carries a collection.
     *
     * @param list<Symbol> $params
     *
     * @return array<string, string>
     */
    private function collectParamTypes(array $params, bool $isVariadic): array
    {
        $types = [];
        $lastIndex = $isVariadic ? count($params) - 1 : count($params);
        for ($i = 0; $i < $lastIndex; ++$i) {
            $param = $params[$i];
            $tag = $this->extractTag($param);
            if ($tag !== null) {
                $types[$param->getName()] = $tag;
            }
        }

        return $types;
    }

    /**
     * @param array<string, string> $locals
     *
     * @phpstan-impure mutates `sawOperator` when a primitive op fires
     */
    private function inferNode(AbstractNode $node, array $locals): ?string
    {
        return match (true) {
            $node instanceof DoNode => $this->inferDo($node, $locals),
            $node instanceof IfNode => $this->inferIf($node, $locals),
            $node instanceof LetNode => $this->inferLet($node, $locals),
            $node instanceof CallNode => $this->inferCall($node, $locals),
            $node instanceof LiteralNode => $this->inferLiteral($node),
            // A literal the constant folder left as a node, because some
            // element is not constant. The container's type is fixed anyway.
            $node instanceof VectorNode => $this->publish(self::ROOTED_PERSISTENTVECTORINTERFACE),
            $node instanceof MapNode => $this->publish(self::ROOTED_PERSISTENTMAPINTERFACE),
            $node instanceof SetNode => $this->publish(self::ROOTED_PERSISTENTHASHSETINTERFACE),
            $node instanceof LocalVarNode => $this->inferLocalVar($node, $locals),
            $node instanceof RecurNode => $this->inferRecur($node, $locals),
            $node instanceof ThrowNode => self::BOTTOM,
            default => null,
        };
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferDo(DoNode $node, array $locals): ?string
    {
        return $this->inferNode($node->getRet(), $locals);
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferIf(IfNode $node, array $locals): ?string
    {
        // Walk the test for its operator side-effect: `(if (php/< x 0) ...)`
        // should mark the inference triggered even though the test's type
        // never reaches the return slot.
        $this->inferNode($node->getTestExpr(), $locals);
        $then = $this->inferNode($node->getThenExpr(), $locals);
        $else = $this->inferNode($node->getElseExpr(), $locals);
        if ($then === null || $else === null) {
            return null;
        }

        if ($then === self::BOTTOM) {
            return $else;
        }

        if ($else === self::BOTTOM) {
            return $then;
        }

        return $then === $else ? $then : null;
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferRecur(RecurNode $node, array $locals): string
    {
        // Recur jumps; it never produces a value. Walk the rebinding
        // expressions so any operator hidden in them still trips the
        // `sawOperator` gate.
        foreach ($node->getExpressions() as $expr) {
            $this->inferNode($expr, $locals);
        }

        return self::BOTTOM;
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferLet(LetNode $node, array $locals): ?string
    {
        $bindings = $node->getBindings();
        $names = [];
        foreach ($bindings as $i => $binding) {
            $name = $this->bindingName($binding);
            $names[$i] = $name;
            if ($this->isSynthetic($binding)) {
                continue;
            }

            $type = $this->inferNode($binding->getInitExpr(), $locals);
            if ($type !== null && $type !== self::BOTTOM && !isset($this->replaceable[$name])) {
                $locals[$name] = $type;
            }
        }

        if ($node->isLoop()) {
            // Loop bindings are rebindable via recur; drop any whose recur
            // argument types disagree with (or are unknown relative to) the
            // initial type, so the body never sees an over-narrow tag.
            //
            // Iterate to a fixpoint: a recur argument is typed against the
            // current locals, so dropping one binding can invalidate another
            // that recurs from it. In `(loop [a 0 b 1] ... (recur b (+' a b)))`
            // `b` is dropped because `+'` is untyped, which then makes `a`
            // (whose recur arg is `b`) untyped too — but only on a re-walk
            // with `b` already removed. A single pass would keep `a` on `b`'s
            // stale type and let the body pass it through as a wrong tag.
            do {
                $changed = false;
                $recurTypes = [];
                $this->collectRecurArgTypes($node->getBodyExpr(), $locals, $recurTypes);
                foreach ($names as $i => $name) {
                    if (!isset($locals[$name])) {
                        continue;
                    }

                    $alts = $recurTypes[$i] ?? null;
                    if ($alts === null || !in_array($locals[$name], $alts, true) || count($alts) > 1) {
                        unset($locals[$name]);
                        $changed = true;
                    }
                }
            } while ($changed);
        }

        return $this->inferNode($node->getBodyExpr(), $locals);
    }

    /**
     * Walks tail-position descendants for `recur` invocations targeting the
     * enclosing loop and records each argument's inferred type per binding
     * index. Nested loops own their own recurs and are skipped.
     *
     * @param array<string, string>     $locals
     * @param array<int, list<?string>> $types
     */
    private function collectRecurArgTypes(AbstractNode $node, array $locals, array &$types): void
    {
        if ($node instanceof RecurNode) {
            foreach ($node->getExpressions() as $i => $expr) {
                $type = $this->inferNode($expr, $locals);
                $types[$i][] = ($type === null || $type === self::BOTTOM) ? null : $type;
            }

            return;
        }

        if ($node instanceof IfNode) {
            $this->collectRecurArgTypes($node->getThenExpr(), $locals, $types);
            $this->collectRecurArgTypes($node->getElseExpr(), $locals, $types);
            return;
        }

        if ($node instanceof DoNode) {
            $this->collectRecurArgTypes($node->getRet(), $locals, $types);
            return;
        }

        if ($node instanceof LetNode && !$node->isLoop()) {
            $this->collectRecurArgTypes($node->getBodyExpr(), $locals, $types);
        }
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferCall(CallNode $node, array $locals): ?string
    {
        $fn = $node->getFn();
        return match (true) {
            $fn instanceof GlobalVarNode => $this->inferGlobalCall($fn),
            $fn instanceof PhpVarNode => $this->inferPhpCall($fn, $node, $locals),
            default => null,
        };
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferPhpCall(PhpVarNode $fn, CallNode $node, array $locals): ?string
    {
        $op = $fn->getName();

        if (isset(self::COMPARISON_OPS[$op])) {
            return $this->publish(self::COMPARISON_OPS[$op]);
        }

        if ($op === '.') {
            return $this->publish('string');
        }

        if (isset(self::NUMERIC_OPS[$op])) {
            $this->sawOperator = true;
            return $this->inferNumeric($op, $node, $locals);
        }

        $pureReturnType = PhpFunctionReturnTypes::strictReturnTypeOf($op);
        if ($pureReturnType !== null) {
            return $this->publish($pureReturnType);
        }

        return null;
    }

    /**
     * Cross-fn propagation: when the tail call resolves to another
     * global definition, trust its `:tag` meta as the inferred return
     * type. The callee's tag is either user-declared or already filled
     * by this inferrer on a previous pass; either way it represents the
     * same contract the call site is bound to honour, so propagating it
     * cannot disagree with what the callee actually returns. Another fn
     * can stand in for a `^:redef` or `^:dynamic` one.
     */
    private function inferGlobalCall(GlobalVarNode $fn): ?string
    {
        if ($fn->isRebindable()) {
            return null;
        }

        if ($fn->getNamespace() === CompilerConstants::PHEL_CORE_NAMESPACE) {
            $constructed = self::CORE_CONSTRUCTORS[$fn->getName()->getName()] ?? null;
            if ($constructed !== null) {
                return $this->publish($constructed);
            }
        }

        if ($this->selfNamespace !== null
            && $this->selfName !== null
            && $fn->getNamespace() === $this->selfNamespace
            && $fn->getName()->getName() === $this->selfName
        ) {
            return null;
        }

        $tag = TagResolver::fromMeta($fn->getMeta());
        return $tag === null ? null : $this->publish($tag);
    }

    private function publish(string $type): string
    {
        $this->sawOperator = true;
        return $type;
    }

    /**
     * @param array<string, string> $locals
     */
    private function inferNumeric(string $operator, CallNode $node, array $locals): ?string
    {
        // A `BOTTOM` operand maps to neither int nor float, so the shared rule
        // treats it as non-numeric and yields null — same as the explicit guard.
        return ArithmeticResultType::ofPhpOperator(
            $operator,
            array_map(fn(AbstractNode $arg): ?string => $this->inferNode($arg, $locals), $node->getArguments()),
        );
    }

    /**
     * A tail that passes an already-typed local straight through — a bare
     * param reference (`(fn [^int x] x)`) or a let/loop binding whose type
     * was inferred earlier — returns exactly that local's type. Publishing
     * it lets the emitter stamp the signature even without an arithmetic
     * operator in the body. Untyped locals stay `null`; bare literals still
     * do not publish, so `(fn [] 5)` remains unannotated.
     *
     * @param array<string, string> $locals
     */
    private function inferLocalVar(LocalVarNode $node, array $locals): ?string
    {
        $type = $locals[$node->getName()->getName()] ?? null;
        return $type === null ? null : $this->publish($type);
    }

    private function inferLiteral(LiteralNode $node): ?string
    {
        $value = $node->getValue();
        return match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_bool($value) => 'bool',
            is_string($value) => 'string',
            // As in `BindingTypeInferrer`: a collection literal arrives here
            // already built, so the interface is read off the value rather
            // than inferred. A function whose tail is one provably returns it.
            $value instanceof PersistentVectorInterface => self::ROOTED_PERSISTENTVECTORINTERFACE,
            $value instanceof PersistentMapInterface => self::ROOTED_PERSISTENTMAPINTERFACE,
            $value instanceof PersistentHashSetInterface => self::ROOTED_PERSISTENTHASHSETINTERFACE,
            $value instanceof PersistentListInterface => self::ROOTED_PERSISTENTLISTINTERFACE,
            default => null,
        };
    }

    private function extractTag(Symbol $param): ?string
    {
        return TagResolver::fromMeta($param->getMeta());
    }

    private function isSynthetic(BindingNode $binding): bool
    {
        $meta = $binding->getSymbol()->getMeta();

        return $meta instanceof PersistentMapInterface
            && $meta->find(Keyword::create(self::SYNTHETIC_BINDING)) === true;
    }

    private function bindingName(BindingNode $binding): string
    {
        return $binding->getShadow()->getName();
    }
}

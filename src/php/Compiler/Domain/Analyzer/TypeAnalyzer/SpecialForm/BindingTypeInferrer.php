<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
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
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpNewNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurNode;
use Phel\Compiler\Domain\Analyzer\Ast\Reference\LocalVarReferences;
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\LiteralArithmeticFolder;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\PhpFunctionReturnTypes;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\CompilerConstants;
use Phel\Shared\TagResolver;

use function array_all;
use function array_key_exists;
use function array_map;
use function count;
use function in_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function str_replace;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Infers a `:tag` for `let` / `loop` bindings: a primitive
 * (`int` / `float` / `bool` / `string`) where the init derives one, else the
 * type the init already carries. Read from their already-analyzed init and
 * grafts it onto the binding symbol — the very `:tag` a hand-written
 * `^int` annotation would carry. With the tag present,
 * {@see LocalVarNode::getInferredType()} reports the type and the emitter
 * lowers `(+ x 1)` / `(< x n)` / `(= x y)` over the binding to a native
 * PHP operator instead of the runtime `phel.core` dispatch.
 *
 * Without this, only `defn` params (via {@see ParamTypeInferrer}) and
 * explicit annotations carry a tag, so a morally-int binding such as
 * `(let [n (php/count v)] (+ n 1))` leaves `n` untyped and every op over
 * it stays on runtime dispatch — which is why hot code reaches for raw
 * `php/` interop operators.
 *
 * The init type is read from literals, sibling/param locals, `php/` interop
 * ops, `phel.core` arithmetic — and from the return `:tag` of any global call
 * (a `phel.core` helper or user `defn`), so a call to a typed fn feeds the
 * binding the same way a hand-written annotation would. Those return tags are
 * themselves author-declared or filled by {@see ReturnTypeInferrer}, and either
 * way `FnSymbol` emits them as the PHP return type, so trusting them here
 * cannot disagree with what the callee returns. A class or `array` return is
 * carried over too; {@see self::isBindableReturnTag} states what is not.
 *
 * Two arms *carry* a type rather than deriving one. A binding whose init is
 * another local is a pure alias, so whatever tag the source holds (a
 * collection class among them) describes it exactly; without that, `(let [w v] (nth w 0))` fell back to runtime
 * dispatch where `(nth v 0)` emitted `$v->get(0)`, and the same drop hit the
 * temp a vector destructure binds the collection to. A binding whose init is a
 * call takes the callee's return tag, on the terms
 * {@see self::isBindableReturnTag} sets out. Three arms know a class from the
 * node alone: a collection literal, a `phel.core` constructor and a `new` of a
 * named class. Every remaining arm computes a type from its operands and so
 * can only answer with a primitive.
 *
 * Inference is intentionally conservative: any binding whose type is not
 * provable is left untouched. A missing tag only ever costs a
 * (correct) runtime dispatch; it never produces a wrong lowering. An
 * inferred tag is byte-identical to the same tag written by hand, so it
 * inherits the emitter's existing specialization guards verbatim.
 *
 * @internal
 */
final class BindingTypeInferrer
{
    /**
     * Arithmetic operations whose integer result can overflow.
     *
     * @var list<string>
     */
    private const array NUMERIC_BINARY_OPS = ['+', '-', '*'];

    /**
     * Arithmetic steps whose integer result can overflow.
     *
     * @var list<string>
     */
    private const array CORE_INC_DEC_OPS = ['inc', 'dec'];

    /**
     * A tag containing any of these characters is a nullable, union or
     * intersection type. None of them names one runtime type, so none can
     * back a binding tag.
     */
    private const string COMPOSITE_TAG_CHARS = '?|&';

    /**
     * PHP type names that are never a concrete instance type a specialisation
     * can dispatch on, plus the three that resolve against the callee's class
     * context rather than the binding's.
     *
     * @var array<string, true>
     */
    private const array NON_BINDABLE_TAGS = [
        'void' => true, 'never' => true, 'null' => true, 'mixed' => true,
        'object' => true, 'iterable' => true, 'callable' => true,
        'self' => true, 'static' => true, 'parent' => true,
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
     * `phel.core` constructors whose result type is fixed by the callee alone,
     * mapped to the interface a binding can dispatch on. Same table
     * {@see Phel\Compiler\Domain\Emitter\OutputEmitter\ConstructorSpecialization}
     * lowers on, for the same reason: each of these names has exactly one
     * meaning, so the type is provable without looking at the arguments.
     * `queue` is absent: it has no interface, only a concrete
     * `Phel\Lang\Collections\Queue\PersistentQueue`, and the collection
     * specialisations dispatch on the interfaces.
     *
     * @var array<string, string>
     */
    private const array CORE_CONSTRUCTORS = [
        'vector' => self::ROOTED_PERSISTENTVECTORINTERFACE,
        'list' => self::ROOTED_PERSISTENTLISTINTERFACE,
        'hash-map' => self::ROOTED_PERSISTENTMAPINTERFACE,
        'array-map' => self::ROOTED_PERSISTENTMAPINTERFACE,
    ];

    /** @var array<string, string> */
    private const array COMPARISON_OPS = [
        '<' => 'bool', '>' => 'bool', '<=' => 'bool', '>=' => 'bool',
        '==' => 'bool', '===' => 'bool', '!=' => 'bool', '!==' => 'bool',
    ];

    /**
     * Dot-namespace + bare name of the `def` whose body is being analyzed,
     * or `null` when anonymous. A binding whose init calls this same global
     * must not read its return `:tag`: the registry entry is from a previous
     * compile of the name, so a redefinition would inherit a stale signal —
     * the guard {@see ReturnTypeInferrer::inferGlobalCall} applies for the
     * symmetric fn-return case.
     */
    private ?string $selfNamespace = null;

    private ?string $selfName = null;

    private bool $constructorTypes = true;

    /**
     * Graft inferred tags onto a `let`'s bindings. Processed in order so a
     * later binding's init can read an earlier sibling's freshly grafted tag.
     * `$boundTo` is the enclosing def's `"ns\name"` (empty when anonymous),
     * used to skip a binding's own recursive self-call return tag.
     *
     * MUST run before the `let`'s body is analyzed. A `let` nested in that body
     * infers its own bindings as it is analyzed, so it can only read an outer
     * tag that is already grafted (#3040). This is the opposite constraint to
     * {@see self::graftLoopBindings}, whose bindings need the `recur` fixpoint
     * and so cannot be typed until the body exists.
     *
     * A type that comes from `new` waits for
     * {@see self::graftLetConstructorTypes}: only the body shows whether PHP
     * can overwrite the object.
     *
     * @param list<BindingNode> $bindings
     */
    public function graftLetBindings(array $bindings, string $boundTo = ''): void
    {
        [$this->selfNamespace, $this->selfName] = $this->splitBoundTo($boundTo);
        $this->constructorTypes = false;
        try {
            foreach ($bindings as $binding) {
                $this->graftBinding($binding, $this->typeOf($binding->getInitExpr()));
            }
        } finally {
            $this->constructorTypes = true;
        }
    }

    /**
     * Tag a `let` binding that {@see self::graftLetBindings} left untagged
     * with the class it gets from `new`, when no later init and nothing in
     * the analyzed body can overwrite it (`php/ref`, a bare argument to a
     * PHP function or an unknown callee, evaluated collection metadata).
     * References built during body analysis read the published type.
     *
     * @param list<BindingNode> $bindings
     */
    public function graftLetConstructorTypes(array $bindings, AbstractNode $body, string $boundTo = ''): void
    {
        [$this->selfNamespace, $this->selfName] = $this->splitBoundTo($boundTo);
        foreach ($bindings as $i => $binding) {
            if (TagResolver::fromMeta($binding->getSymbol()->getMeta()) !== null) {
                continue;
            }

            $type = $this->typeOf($binding->getInitExpr());
            if ($type !== null && !$this->mayBeOverwritten($binding, $bindings, $i, $body)) {
                $this->graftBinding($binding, $type, fromConstructor: true);
            }
        }
    }

    /**
     * Graft inferred tags onto a `loop`'s bindings. A loop binding is
     * rebindable via `recur`, so a tag is kept only when the init type AND
     * every `recur` argument for that slot agree on one primitive; on any
     * disagreement or unknown arm the binding is left untyped, so the body
     * never sees an over-narrow tag.
     *
     * MUST run after the loop body is analyzed because the `recur` nodes live
     * there. The copied symbol replaces the binding's symbol for emission; an
     * environment fact publishes the type to already-built local references.
     *
     * @param list<BindingNode> $bindings
     */
    public function graftLoopBindings(array $bindings, AbstractNode $body, string $boundTo = ''): void
    {
        [$this->selfNamespace, $this->selfName] = $this->splitBoundTo($boundTo);

        // Seed each binding's type (a user-written tag, else the inferred init
        // type) first, so a recur arg that reads a sibling counter (or the
        // binding itself, e.g. `(recur (+ i 1))`) types against the loop's own
        // bindings — the fixpoint order the return-type inferrer also relies on.
        $seeded = [];
        $fromConstructor = [];
        foreach ($bindings as $i => $binding) {
            $declared = $this->declaredTag($binding->getSymbol());
            [$type, $constructor] = $declared === null
                ? $this->loopInitType($binding, $bindings, $i, $body)
                : [$declared, false];
            if ($type !== null) {
                $name = $binding->getShadow()->getName();
                $seeded[$name] = $type;
                if ($constructor) {
                    $fromConstructor[$name] = true;
                }
            }
        }

        if ($seeded === []) {
            return;
        }

        $stable = $this->stableRecurTypes(
            $body,
            array_map(static fn(BindingNode $binding): Symbol => $binding->getShadow(), $bindings),
            $seeded,
            $fromConstructor,
        );

        foreach ($bindings as $binding) {
            $name = $binding->getShadow()->getName();
            if (!isset($stable[$name])) {
                $symbol = $binding->getSymbol();
                $binding->replaceSymbol($symbol->withMeta($symbol->getMeta()?->remove(Keyword::create('tag'))));
                continue;
            }

            $this->graftBinding($binding, $stable[$name], isset($fromConstructor[$name]));
        }
    }

    /**
     * @param list<Symbol>          $params
     * @param array<string, string> $types
     * @param array<string, true>   $constructorSlots
     *
     * @return array<string, string>
     */
    public function stableRecurTypes(AbstractNode $body, array $params, array $types, array $constructorSlots = []): array
    {
        if ($types === []) {
            return [];
        }

        $constructorsByPosition = [];
        foreach ($params as $i => $param) {
            if (isset($constructorSlots[$param->getName()])) {
                $constructorsByPosition[$i] = true;
            }
        }

        $locals = $types;
        do {
            $changed = false;
            $recurArgTypes = [];
            // Constructor facts may stabilize only slots checked for writes in their scopes.
            $plainLocals = $locals;
            foreach ($constructorSlots as $name => $_) {
                $plainLocals[$name] = null;
            }

            try {
                $this->collectRecurArgTypes(
                    $body,
                    function (AbstractNode $expr, int $i) use ($locals, $plainLocals, $constructorsByPosition): ?string {
                        $this->constructorTypes = isset($constructorsByPosition[$i]);

                        return $this->typeOf($expr, $this->constructorTypes ? $locals : $plainLocals);
                    },
                    $recurArgTypes,
                );
            } finally {
                $this->constructorTypes = true;
            }

            foreach ($params as $i => $param) {
                $name = $param->getName();
                if (!isset($types[$name]) || $this->recurArgsAgree($recurArgTypes[$i] ?? null, $types[$name])) {
                    continue;
                }

                unset($types[$name]);
                $locals[$name] = null;
                $changed = true;
            }
        } while ($changed);

        return $types;
    }

    /**
     * `null` means no `recur` rebinds this slot (it keeps its init value every
     * iteration, so the init type is exact). Otherwise every recorded arm must
     * be the init type; an unknown arm (`null` element) counts as disagreement.
     *
     * Multiple arms that all agree are fine — unlike `ReturnTypeInferrer`'s
     * stricter return-type rule, which drops a slot rebound from more than one
     * `recur` site outright. Two arms agreeing on the same primitive cannot make
     * the binding any other type, so keeping the tag is sound here.
     *
     * @param list<?string>|null $alts
     */
    private function recurArgsAgree(?array $alts, string $initType): bool
    {
        if ($alts === null) {
            return true;
        }

        return array_all($alts, static fn(?string $alt): bool => $alt === $initType);
    }

    /**
     * Walks tail-position descendants for `recur` invocations targeting the
     * enclosing loop and records each argument's inferred type per binding
     * slot. Nested loops own their own `recur`s and are skipped.
     *
     * @param callable(AbstractNode, int): ?string $readType
     * @param array<int, list<?string>>            $types
     */
    private function collectRecurArgTypes(AbstractNode $node, callable $readType, array &$types): void
    {
        if ($node instanceof RecurNode) {
            foreach ($node->getExpressions() as $i => $expr) {
                $types[$i][] = $readType($expr, $i);
            }

            return;
        }

        if ($node instanceof IfNode) {
            $this->collectRecurArgTypes($node->getThenExpr(), $readType, $types);
            $this->collectRecurArgTypes($node->getElseExpr(), $readType, $types);
            return;
        }

        if ($node instanceof DoNode) {
            $this->collectRecurArgTypes($node->getRet(), $readType, $types);
            return;
        }

        if ($node instanceof LetNode && !$node->isLoop()) {
            $this->collectRecurArgTypes($node->getBodyExpr(), $readType, $types);
        }
    }

    /**
     * Tag of an already-analyzed expression node, or `null` when it has none.
     * `$locals` maps a loop binding's shadow name to its seeded type for
     * `recur` arg typing.
     *
     * A `LocalVarNode` yields its tag verbatim (see the class docblock: an
     * alias carries a class tag over too), as does a call to a fn with a
     * bindable return type. A collection literal, a core constructor and a
     * `new` of a named class answer with that class; every other arm derives
     * a type and so answers only with `int`, `float`, `bool`, `string` or
     * `null`.
     * The derivations stay narrow on their own: {@see ArithmeticResultType}
     * rejects any operand that is not `int` or `float`, so a class tag
     * reaching one of them bails rather than lowering to a native operator.
     *
     * @param array<string, ?string> $locals
     */
    private function typeOf(AbstractNode $node, array $locals = []): ?string
    {
        if ($node instanceof LiteralNode) {
            return $this->literalType($node->getValue());
        }

        if ($node instanceof LocalVarNode) {
            $name = $node->getName()->getName();
            return array_key_exists($name, $locals) ? $locals[$name] : $node->getInferredType($this->constructorTypes);
        }

        // A collection literal whose elements are not all constant stays a
        // node rather than being folded into a `LiteralNode`. The container's
        // type is fixed either way; only its contents are dynamic.
        if ($node instanceof VectorNode) {
            return self::ROOTED_PERSISTENTVECTORINTERFACE;
        }

        if ($node instanceof MapNode) {
            return self::ROOTED_PERSISTENTMAPINTERFACE;
        }

        if ($node instanceof SetNode) {
            return self::ROOTED_PERSISTENTHASHSETINTERFACE;
        }

        if ($node instanceof CallNode) {
            return $this->callType($node, $locals);
        }

        if ($node instanceof PhpNewNode) {
            return $this->constructorTypes ? $this->newType($node) : null;
        }

        // Control-flow inits. `(let [n (if c 1 2)] ...)` left `n` untagged, so
        // every later use of it paid a registry dispatch even though both arms
        // are statically the same primitive. {@see collectRecurArgTypes} above
        // already walks these three node kinds with the same accessors; this
        // reads their value instead of their `recur` arguments.
        if ($node instanceof DoNode) {
            return $this->typeOf($node->getRet(), $locals);
        }

        if ($node instanceof IfNode) {
            // Both arms must agree. A disagreement, or an arm this cannot type,
            // yields null, which is exactly the untagged status quo. There is no
            // `@bottom` here as there is in {@see ReturnTypeInferrer}: a `throw`
            // arm types as null and suppresses the tag rather than deferring to
            // its sibling. Conservative, and never wrong.
            $then = $this->typeOf($node->getThenExpr(), $locals);
            if ($then === null) {
                return null;
            }

            return $then === $this->typeOf($node->getElseExpr(), $locals) ? $then : null;
        }

        // A loop is excluded for the same reason it is in `collectRecurArgTypes`:
        // its body type depends on the recur fixpoint, not on a single walk.
        if ($node instanceof LetNode && !$node->isLoop()) {
            return $this->typeOf($node->getBodyExpr(), $locals);
        }

        return null;
    }

    /**
     * @param array<string, ?string> $locals
     */
    private function callType(CallNode $node, array $locals): ?string
    {
        $fn = $node->getFn();
        return match (true) {
            $fn instanceof PhpVarNode => $this->phpCallType($fn->getName(), $node, $locals),
            $fn instanceof GlobalVarNode => $this->globalCallType($fn, $node, $locals),
            default => null,
        };
    }

    /**
     * @param array<string, ?string> $locals
     */
    private function phpCallType(string $op, CallNode $node, array $locals): ?string
    {
        if (isset(self::COMPARISON_OPS[$op])) {
            return self::COMPARISON_OPS[$op];
        }

        if (in_array($op, self::NUMERIC_BINARY_OPS, true)) {
            return $this->numericResultType($node, $locals);
        }

        return PhpFunctionReturnTypes::strictReturnTypeOf($op);
    }

    /**
     * The type a call to a Phel global contributes to a binding.
     *
     * Integer arithmetic can promote to BigInt, so it does not fix a binding's primitive type.
     *
     * Any other global — a `phel.core` helper or a user `defn` — contributes
     * its declared or inferred primitive return `:tag`, so
     * `(let [s (make-greeting x)] (str s "!"))` types `s` from `make-greeting`'s
     * `:string` return. Non-primitive tags and untagged fns stay on dispatch.
     *
     * @param array<string, ?string> $locals
     */
    private function globalCallType(GlobalVarNode $fn, CallNode $node, array $locals): ?string
    {
        if ($fn->getNamespace() === CompilerConstants::PHEL_CORE_NAMESPACE) {
            $name = $fn->getName()->getName();

            if ((in_array($name, self::NUMERIC_BINARY_OPS, true) || in_array($name, self::CORE_INC_DEC_OPS, true))
                && array_all($node->getArguments(), static fn(AbstractNode $arg): bool => $arg instanceof LiteralNode)) {
                return $this->literalType(new LiteralArithmeticFolder()->fold($name, $node->getArguments()));
            }

            if (in_array($name, self::NUMERIC_BINARY_OPS, true)) {
                return $this->numericResultType($node, $locals);
            }

            if (isset(self::CORE_CONSTRUCTORS[$name])) {
                return self::CORE_CONSTRUCTORS[$name];
            }

            if (in_array($name, self::CORE_INC_DEC_OPS, true)) {
                $args = $node->getArguments();
                if (count($args) !== 1) {
                    return null;
                }

                $type = $this->typeOf($args[0], $locals);
                return $type === 'float' ? 'float' : null;
            }
        }

        return $this->globalReturnTag($fn);
    }

    /**
     * The callee's declared or inferred return `:tag`, kept only when a binding
     * can stand on it (see {@see self::isBindableReturnTag}).
     * A recursive self-call is skipped so a redefinition never reads its own
     * stale registry tag.
     */
    private function globalReturnTag(GlobalVarNode $fn): ?string
    {
        if ($this->selfNamespace !== null
            && $this->selfName !== null
            && $fn->getNamespace() === $this->selfNamespace
            && $fn->getName()->getName() === $this->selfName
        ) {
            return null;
        }

        $tag = TagResolver::fromMeta($fn->getMeta());
        return $this->isBindableReturnTag($tag) ? $tag : null;
    }

    /**
     * @param list<BindingNode> $bindings
     *
     * @return array{?string, bool}
     */
    private function loopInitType(BindingNode $binding, array $bindings, int $index, AbstractNode $body): array
    {
        $this->constructorTypes = false;
        try {
            $plain = $this->typeOf($binding->getInitExpr());
        } finally {
            $this->constructorTypes = true;
        }

        $type = $this->typeOf($binding->getInitExpr());
        if ($type === $plain || $this->mayBeOverwritten($binding, $bindings, $index, $body)) {
            return [$plain, false];
        }

        return [$type, true];
    }

    /**
     * @param list<BindingNode> $bindings
     */
    private function mayBeOverwritten(BindingNode $binding, array $bindings, int $index, AbstractNode $body): bool
    {
        $shadow = $binding->getShadow();
        for ($i = $index + 1, $n = count($bindings); $i < $n; ++$i) {
            if (LocalVarReferences::mayBeMutated($bindings[$i]->getInitExpr(), $shadow)) {
                return true;
            }
        }

        return LocalVarReferences::mayBeMutated($body, $shadow);
    }

    /**
     * `new` yields exactly the named class. Rooted for the same reason as the
     * collection interfaces above; `self`, `static` and `parent` stay out.
     */
    private function newType(PhpNewNode $node): ?string
    {
        $classExpr = $node->getClassExpr();
        if (!$classExpr instanceof PhpClassNameNode) {
            return null;
        }

        $class = ltrim($classExpr->getAbsolutePhpName(), '\\');

        return $this->isBindableReturnTag($class) ? '\\' . $class : null;
    }

    /**
     * Whether a callee's return `:tag` describes the binding it initialises.
     *
     * A `def`'s `:tag` over an `fn` **is** that fn's return type: `FnSymbol`
     * emits it on every arity's closure, so PHP enforces it on the way out and
     * the tag is a guarantee rather than a hope. That makes a class or `array`
     * return as trustworthy as the `int` this used to be limited to, and the
     * narrowing was an inconsistency rather than caution: `array` already
     * propagates param to param, and {@see ReturnTypeInferrer::inferGlobalCall}
     * already trusts the same tag wholesale for the *caller's* return type.
     *
     * Three groups stay out:
     *
     * - Anything composite (`?X`, `X|Y`, `X&Y`). A nullable collection is the
     *   dangerous one: `TypedCollectionMethodSpecialization` would lower
     *   `(nth a 0)` to `$a->get(0)` on a value that is allowed to be nil.
     * - PHP's non-instance pseudo-types. They match no specialisation, so
     *   keeping them buys nothing and only puts noise in the `@var` doctag.
     * - `self` / `static` / `parent`, which resolve against the *callee's*
     *   class context and would mean something else at the binding.
     */
    private function isBindableReturnTag(?string $tag): bool
    {
        if ($tag === null || strpbrk($tag, self::COMPOSITE_TAG_CHARS) !== false) {
            return false;
        }

        return !isset(self::NON_BINDABLE_TAGS[strtolower($tag)]);
    }

    /**
     * Integer results may promote, while known float operands keep floating arithmetic.
     *
     * @param array<string, ?string> $locals
     */
    private function numericResultType(CallNode $node, array $locals): ?string
    {
        return ArithmeticResultType::fromOperands(
            array_map(fn(AbstractNode $arg): ?string => $this->typeOf($arg, $locals), $node->getArguments()),
        );
    }

    private function literalType(mixed $value): ?string
    {
        return match (true) {
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_bool($value) => 'bool',
            is_string($value) => 'string',
            // A collection literal reaches here already built: the constant
            // folder hoists `[1 2 3]` to a `\Phel::vector(...)` evaluated once.
            // The value in hand *is* the collection, so its interface is not
            // inferred but observed.
            $value instanceof PersistentVectorInterface => self::ROOTED_PERSISTENTVECTORINTERFACE,
            $value instanceof PersistentMapInterface => self::ROOTED_PERSISTENTMAPINTERFACE,
            $value instanceof PersistentHashSetInterface => self::ROOTED_PERSISTENTHASHSETINTERFACE,
            $value instanceof PersistentListInterface => self::ROOTED_PERSISTENTLISTINTERFACE,
            default => null,
        };
    }

    /**
     * Apply a binding's effective tag. `$inferredType` is the type derived from
     * the init (or `recur`-agreed type for a loop); a user-written `:tag` on the
     * binding symbol takes precedence over it.
     */
    private function graftBinding(BindingNode $binding, ?string $inferredType, bool $fromConstructor = false): void
    {
        $declared = $this->declaredTag($binding->getSymbol());
        $tag = $declared ?? $inferredType;
        if ($tag === null) {
            return;
        }

        // Stamp an inferred tag on the binding symbol for the emitter's
        // `/** @var T */` doctag; a user-written tag is already there.
        if ($declared === null) {
            $symbol = $binding->getSymbol();
            $binding->getEnv()->publishInferredType($symbol, $tag, $fromConstructor);
            $binding->replaceSymbol($this->withTag($symbol, $tag));
        }

        // Mirror onto the shadow — the unique instance a reference resolves to
        // (LetEmitter names the variable after it). Binding the tag there lets
        // `LocalVarNode::getInferredType` read it exactly, so a name reused in a
        // nested scope no longer inherits the outer binding's tag.
        $shadow = $binding->getShadow();
        $binding->getEnv()->publishInferredType($shadow, $tag, $fromConstructor);
        // Keep constructor provenance in the environment when another binding reads this shadow.
        if (!$fromConstructor) {
            $binding->replaceShadow($this->withTag($shadow, $tag));
        }
    }

    private function declaredTag(Symbol $symbol): ?string
    {
        return TagResolver::fromMeta($symbol->getMeta());
    }

    /**
     * Splits a `"namespace\\name"` bound-to string (the enclosing def, set by
     * {@see DefSymbol}) into the analyzer's dot-separated namespace and bare
     * name, matching {@see GlobalVarNode::getNamespace()}. Returns `[null, null]`
     * for an anonymous fn so the self-call guard never fires spuriously.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function splitBoundTo(string $boundTo): array
    {
        $pos = strrpos($boundTo, '\\');
        if ($pos === false) {
            return [null, null];
        }

        $ns = str_replace('\\', '.', substr($boundTo, 0, $pos));
        $name = substr($boundTo, $pos + 1);
        if ($ns === '' || $name === '') {
            return [null, null];
        }

        return [$ns, $name];
    }

    private function withTag(Symbol $symbol, string $type): Symbol
    {
        $merged = ($symbol->getMeta() ?? Phel::map())->put(Keyword::create('tag'), Symbol::create($type));

        return $symbol->withMeta($merged);
    }
}

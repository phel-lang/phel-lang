<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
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
use Phel\Compiler\Domain\Analyzer\Ast\SetNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\LiteralArithmeticFolder;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\PhpFunctionReturnTypes;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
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
use function strtolower;

/**
 * @internal
 */
final readonly class BindingInitTyper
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

    public function __construct(
        private ?string $selfNamespace = null,
        private ?string $selfName = null,
    ) {}

    /**
     * Tag of an already-analyzed expression node, or `null` when it has none.
     * `$locals` maps a loop binding's shadow name to its seeded type for
     * `recur` arg typing.
     *
     * A `LocalVarNode` yields its tag verbatim (an alias carries a class tag over too), as does a call to a fn with a
     * bindable return type. Collection literals and core constructors also
     * carry class types; every other arm derives
     * a type and so answers only with `int`, `float`, `bool`, `string` or
     * `null`.
     * The derivations stay narrow on their own: {@see ArithmeticResultType}
     * rejects any operand that is not `int` or `float`, so a class tag
     * reaching one of them bails rather than lowering to a native operator.
     *
     * @param array<string, ?string> $locals
     */
    public function typeOf(AbstractNode $node, array $locals = []): ?string
    {
        if ($node instanceof LiteralNode) {
            return $this->literalType($node->getValue());
        }

        if ($node instanceof LocalVarNode) {
            $name = $node->getName()->getName();
            return array_key_exists($name, $locals) ? $locals[$name] : $node->getInferredType(includeConstructorTypes: false);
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

        // Control-flow inits. `(let [n (if c 1 2)] ...)` left `n` untagged, so
        // every later use of it paid a registry dispatch even though both arms
        // are statically the same primitive.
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

        // A loop body depends on the recur fixpoint.
        if ($node instanceof LetNode && !$node->isLoop()) {
            return $this->typeOf($node->getBodyExpr(), $locals);
        }

        return null;
    }

    public function constructorType(AbstractNode $node): ?string
    {
        if ($node instanceof PhpNewNode) {
            return $this->newType($node);
        }

        if ($node instanceof DoNode) {
            return $this->constructorType($node->getRet());
        }

        if ($node instanceof IfNode) {
            $then = $this->constructorType($node->getThenExpr());

            return $then === $this->constructorType($node->getElseExpr()) ? $then : null;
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
            return ArithmeticResultType::ofPhpOperator($op, $this->operandTypes($node, $locals));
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
                return ArithmeticResultType::ofCoreFunction($this->operandTypes($node, $locals));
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
     * stale registry tag, and a `^:redef` or `^:dynamic` fn because another one
     * can stand in for it.
     */
    private function globalReturnTag(GlobalVarNode $fn): ?string
    {
        if ($fn->isRebindable()) {
            return null;
        }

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
     * @param array<string, ?string> $locals
     *
     * @return list<?string>
     */
    private function operandTypes(CallNode $node, array $locals): array
    {
        return array_map(fn(AbstractNode $arg): ?string => $this->typeOf($arg, $locals), $node->getArguments());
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
}

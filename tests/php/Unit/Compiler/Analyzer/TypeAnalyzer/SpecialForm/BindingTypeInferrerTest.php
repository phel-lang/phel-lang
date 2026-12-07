<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\BindingNode;
use Phel\Compiler\Domain\Analyzer\Ast\CallNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpNewNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpRefNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurFrame;
use Phel\Compiler\Domain\Analyzer\Ast\RecurNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\BindingTypeInferrer;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Lang\Volatile;
use Phel\Shared\CompilerConstants;
use PHPUnit\Framework\TestCase;

use function is_string;

/**
 * Pins the graft contract directly — what integration fixtures can only
 * observe transitively through emitted PHP. A grafted tag must land on BOTH
 * the binding symbol (for the emitter's doctag) and its shadow (the instance
 * a reference resolves to), an explicit user tag must always win, an
 * untypeable init must leave the binding untouched, and a pure alias must
 * carry its source's tag over verbatim, class tags included.
 */
final class BindingTypeInferrerTest extends TestCase
{
    private NodeEnvironmentInterface $env;

    protected function setUp(): void
    {
        $this->env = NodeEnvironment::empty();
    }

    public function test_int_literal_grafts_int_on_symbol_and_shadow(): void
    {
        $binding = $this->letBinding('n', new LiteralNode($this->env, 7));
        $originalSymbol = $binding->getSymbol();
        $originalShadow = $binding->getShadow();

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertNotSame($originalSymbol, $binding->getSymbol());
        self::assertNotSame($originalShadow, $binding->getShadow());
        self::assertNull($this->tagOf($originalSymbol));
        self::assertNull($this->tagOf($originalShadow));
        self::assertSame('int', $this->tagOf($binding->getSymbol()));
        self::assertSame(
            'int',
            $this->tagOf($binding->getShadow()),
            'tag must be mirrored onto the shadow the reference resolves to',
        );
    }

    public function test_literal_primitive_tags(): void
    {
        $float = $this->letBinding('f', new LiteralNode($this->env, 1.5));
        $bool = $this->letBinding('b', new LiteralNode($this->env, true));
        $string = $this->letBinding('s', new LiteralNode($this->env, 'x'));

        new BindingTypeInferrer()->graftLetBindings([$float, $bool, $string]);

        self::assertSame('float', $this->tagOf($float->getSymbol()));
        self::assertSame('bool', $this->tagOf($bool->getSymbol()));
        self::assertSame('string', $this->tagOf($string->getSymbol()));
    }

    public function test_late_loop_tag_reaches_an_already_analyzed_shadow_reference(): void
    {
        $binding = $this->letBinding('n', new LiteralNode($this->env, 7));
        $originalShadow = $binding->getShadow();
        $bodyEnv = $this->env->withLocalAndShadow($binding->getSymbol(), $originalShadow);
        $reference = new LocalVarNode($bodyEnv, $originalShadow);

        new BindingTypeInferrer()->graftLoopBindings(
            [$binding],
            new LiteralNode($bodyEnv, null),
        );

        self::assertNull($this->tagOf($originalShadow));
        self::assertSame('int', $reference->getInferredType());
        self::assertSame('int', $this->tagOf($binding->getShadow()));
    }

    public function test_user_written_tag_wins_over_inferred(): void
    {
        // `^float` whose init infers int must stay float — on both instances.
        $symbol = Symbol::create('n')
            ->withMeta(Phel::map(Keyword::create('tag'), Symbol::create('float')));
        $binding = new BindingNode($this->env, $symbol, Symbol::gen('n_'), new LiteralNode($this->env, 1));

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertSame('float', $this->tagOf($binding->getSymbol()));
        self::assertSame('float', $this->tagOf($binding->getShadow()));
    }

    public function test_php_count_infers_int_and_floor_infers_float(): void
    {
        $count = $this->letBinding('c', $this->phpCall('count', [new LiteralNode($this->env, null)]));
        // `php/floor` returns float, not int — guards the PhpFunctionReturnTypes float entries.
        $floor = $this->letBinding('f', $this->phpCall('floor', [new LiteralNode($this->env, 1.5)]));

        new BindingTypeInferrer()->graftLetBindings([$count, $floor]);

        self::assertSame('int', $this->tagOf($count->getSymbol()));
        self::assertSame('float', $this->tagOf($floor->getSymbol()));
    }

    public function test_untypeable_init_leaves_binding_untagged(): void
    {
        // `php/aget` is not in the fixed-return table (element type is unknown).
        $binding = $this->letBinding('x', $this->phpCall('aget', [
            new LiteralNode($this->env, null),
            new LiteralNode($this->env, 0),
        ]));

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertNull($this->tagOf($binding->getSymbol()));
        self::assertNull($this->tagOf($binding->getShadow()));
    }

    public function test_core_arithmetic_and_inc_infer_int(): void
    {
        $sum = $this->letBinding('s', $this->coreCall('+', [
            new LiteralNode($this->env, 1),
            new LiteralNode($this->env, 2),
        ]));
        $inc = $this->letBinding('i', $this->coreCall('inc', [new LiteralNode($this->env, 1)]));

        new BindingTypeInferrer()->graftLetBindings([$sum, $inc]);

        self::assertSame('int', $this->tagOf($sum->getSymbol()));
        self::assertSame('int', $this->tagOf($inc->getSymbol()));
    }

    public function test_overflowing_literal_arithmetic_leaves_binding_untagged(): void
    {
        $sum = $this->letBinding('sum', $this->coreCall('+', [
            new LiteralNode($this->env, PHP_INT_MAX),
            new LiteralNode($this->env, 1),
        ]));
        new BindingTypeInferrer()->graftLetBindings([$sum]);

        self::assertNull($this->tagOf($sum->getSymbol()));
        self::assertNull($this->tagOf($sum->getShadow()));
    }

    public function test_float_operand_promotes_arithmetic_to_float(): void
    {
        $product = $this->letBinding('m', $this->coreCall('*', [
            new LiteralNode($this->env, 2),
            new LiteralNode($this->env, 1.5),
        ]));

        new BindingTypeInferrer()->graftLetBindings([$product]);

        self::assertSame('float', $this->tagOf($product->getSymbol()));
    }

    public function test_user_global_primitive_return_tag_types_binding(): void
    {
        // (let [s (app/greet x)] ...) where app/greet is `:tag string`.
        $binding = $this->letBinding('s', $this->taggedGlobalCall('app', 'greet', 'string'));

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertSame('string', $this->tagOf($binding->getSymbol()));
        self::assertSame('string', $this->tagOf($binding->getShadow()));
    }

    public function test_composite_return_tag_is_not_grafted(): void
    {
        // A nullable, union or intersection return names no single runtime
        // type. The nullable collection is the dangerous one: the typed-vector
        // specialisation would lower `(nth a 0)` to `$a->get(0)` on a value the
        // signature allows to be nil.
        foreach (['?int', '?\\Phel\\Lang\\Collections\\Vector\\PersistentVectorInterface', 'int|string', 'A&B'] as $tag) {
            $binding = $this->letBinding('x', $this->taggedGlobalCall('app', 'find', $tag));

            new BindingTypeInferrer()->graftLetBindings([$binding]);

            self::assertNull($this->tagOf($binding->getSymbol()), $tag);
            self::assertNull($this->tagOf($binding->getShadow()), $tag);
        }
    }

    public function test_class_and_array_return_tags_type_the_binding(): void
    {
        // A `def`'s `:tag` over an `fn` is emitted as that fn's return type on
        // every arity, so PHP enforces it: as trustworthy as the `int` this was
        // once limited to.
        $vector = $this->letBinding('v', $this->taggedGlobalCall('app', 'mkvec', PersistentVectorInterface::class));
        $array = $this->letBinding('a', $this->taggedGlobalCall('app', 'mkarr', 'array'));

        new BindingTypeInferrer()->graftLetBindings([$vector, $array]);

        self::assertSame(PersistentVectorInterface::class, $this->tagOf($vector->getSymbol()));
        self::assertSame(PersistentVectorInterface::class, $this->tagOf($vector->getShadow()));
        self::assertSame('array', $this->tagOf($array->getSymbol()));
    }

    public function test_non_instance_return_tags_are_not_grafted(): void
    {
        // `void` / `never` / `mixed` and friends match no specialisation, and
        // `self` / `static` / `parent` mean the callee's class, not this one.
        foreach (['void', 'never', 'null', 'mixed', 'object', 'iterable', 'callable', 'self', 'static', 'parent'] as $tag) {
            $binding = $this->letBinding('x', $this->taggedGlobalCall('app', 'find', $tag));

            new BindingTypeInferrer()->graftLetBindings([$binding]);

            self::assertNull($this->tagOf($binding->getSymbol()), $tag);
        }
    }

    public function test_recursive_self_call_return_tag_is_skipped(): void
    {
        // Inside `(defn app\\counter ...)`, a binding calling `counter` must not
        // read its own registry tag — it may be stale from a prior compile.
        $binding = $this->letBinding('y', $this->taggedGlobalCall('app', 'counter', 'int'));

        new BindingTypeInferrer()->graftLetBindings([$binding], 'app\\counter');

        self::assertNull($this->tagOf($binding->getSymbol()));
    }

    public function test_other_global_return_tag_is_read_despite_bound_to(): void
    {
        // The self-skip is name-scoped: a call to a *different* global still
        // contributes its tag even while analyzing `app\\counter`'s body.
        $binding = $this->letBinding('s', $this->taggedGlobalCall('app', 'greet', 'string'));

        new BindingTypeInferrer()->graftLetBindings([$binding], 'app\\counter');

        self::assertSame('string', $this->tagOf($binding->getSymbol()));
    }

    public function test_class_tag_survives_a_rebinding(): void
    {
        // `(let [w v] ...)` where `v` is a tagged vector. The binding is a pure
        // alias, so `w` is provably the same runtime type. Without this the
        // rebinding dropped the tag and every accessor over `w` fell back to
        // the runtime dispatch `v` was already skipping.
        $binding = $this->letBinding('w', $this->taggedLocal('v', PersistentVectorInterface::class));

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertSame(PersistentVectorInterface::class, $this->tagOf($binding->getSymbol()));
        self::assertSame(PersistentVectorInterface::class, $this->tagOf($binding->getShadow()));
    }

    public function test_class_tagged_alias_does_not_become_a_numeric_operand(): void
    {
        // Aliasing propagates the tag verbatim, but arithmetic over it must
        // still bail: only `int`/`float` operands lower to a native operator.
        $binding = $this->letBinding('n', $this->coreCall('+', [
            $this->taggedLocal('v', PersistentVectorInterface::class),
            new LiteralNode($this->env, 1),
        ]));

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertNull($this->tagOf($binding->getSymbol()));
    }

    public function test_untagged_local_alias_stays_untagged(): void
    {
        $binding = $this->letBinding('w', new LocalVarNode($this->env, Symbol::create('v')));

        new BindingTypeInferrer()->graftLetBindings([$binding]);

        self::assertNull($this->tagOf($binding->getSymbol()));
        self::assertNull($this->tagOf($binding->getShadow()));
    }

    public function test_new_types_the_binding_as_the_rooted_class_only_after_the_body(): void
    {
        $phelClass = $this->letBinding('acc', $this->newOf(Symbol::create('\\' . Volatile::class)));
        $rooted = $this->letBinding('obj', $this->newOf(Symbol::create('\\ArrayObject')));
        $bare = $this->letBinding('std', $this->newOf(Symbol::create('stdClass')));
        $bindings = [$phelClass, $rooted, $bare];
        $inferrer = new BindingTypeInferrer();

        $inferrer->graftLetBindings($bindings);
        self::assertNull($this->tagOf($phelClass->getSymbol()));

        $inferrer->graftLetConstructorTypes($bindings, new LiteralNode($this->env, null));
        self::assertSame('\\' . Volatile::class, $this->tagOf($phelClass->getSymbol()));
        $reference = new LocalVarNode($this->env, $phelClass->getShadow());
        self::assertSame('\\' . Volatile::class, $reference->getInferredType());
        self::assertNull($reference->getInferredType(includeConstructorTypes: false));
        self::assertSame('\\ArrayObject', $this->tagOf($rooted->getSymbol()));
        self::assertSame('\\stdClass', $this->tagOf($bare->getSymbol()));
    }

    public function test_new_of_a_computed_or_context_class_leaves_binding_untagged(): void
    {
        $computed = $this->letBinding('x', new PhpNewNode($this->env, new LocalVarNode($this->env, Symbol::create('cls')), []));
        $static = $this->letBinding('y', $this->newOf(Symbol::create('static')));

        new BindingTypeInferrer()->graftLetConstructorTypes([$computed, $static], new LiteralNode($this->env, null));

        self::assertNull($this->tagOf($computed->getSymbol()));
        self::assertNull($this->tagOf($static->getSymbol()));
    }

    public function test_user_written_tag_wins_over_new(): void
    {
        $binding = new BindingNode(
            $this->env,
            Symbol::create('acc')->withMeta(Phel::map(Keyword::create('tag'), Symbol::create('object'))),
            Symbol::gen('acc_'),
            $this->newOf(Symbol::create('\\ArrayObject')),
        );
        $inferrer = new BindingTypeInferrer();

        $inferrer->graftLetBindings([$binding]);
        $inferrer->graftLetConstructorTypes([$binding], new LiteralNode($this->env, null));

        self::assertSame('object', $this->tagOf($binding->getSymbol()));
    }

    public function test_loop_binding_keeps_a_new_type_only_when_every_recur_agrees(): void
    {
        $agreeing = $this->letBinding('o', $this->newOf(Symbol::create('\\ArrayObject')));
        $disagreeing = $this->letBinding('p', $this->newOf(Symbol::create('\\ArrayObject')));
        $frame = new RecurFrame([$agreeing->getShadow(), $disagreeing->getShadow()]);
        $body = new RecurNode($this->env, $frame, [
            $this->newOf(Symbol::create('\\ArrayObject')),
            new LiteralNode($this->env, null),
        ]);

        new BindingTypeInferrer()->graftLoopBindings([$agreeing, $disagreeing], $body);

        self::assertSame('\\ArrayObject', $this->tagOf($agreeing->getSymbol()));
        self::assertNull($this->tagOf($disagreeing->getSymbol()));
    }

    public function test_new_binding_the_body_may_overwrite_stays_untagged(): void
    {
        $overwritten = $this->letBinding('o', $this->newOf(Symbol::create('\\ArrayObject')));
        $kept = $this->letBinding('q', $this->newOf(Symbol::create('\\ArrayObject')));
        $body = $this->refTo($overwritten);

        new BindingTypeInferrer()->graftLetConstructorTypes([$overwritten, $kept], $body);

        self::assertNull($this->tagOf($overwritten->getSymbol()));
        self::assertSame('\\ArrayObject', $this->tagOf($kept->getSymbol()));
    }

    public function test_new_binding_a_later_init_may_overwrite_stays_untagged(): void
    {
        $overwritten = $this->letBinding('o', $this->newOf(Symbol::create('\\ArrayObject')));
        $later = $this->letBinding('r', $this->refTo($overwritten));

        new BindingTypeInferrer()->graftLetConstructorTypes([$overwritten, $later], new LiteralNode($this->env, null));

        self::assertNull($this->tagOf($overwritten->getSymbol()));
    }

    public function test_loop_new_binding_the_body_may_overwrite_stays_untagged(): void
    {
        $binding = $this->letBinding('o', $this->newOf(Symbol::create('\\ArrayObject')));

        new BindingTypeInferrer()->graftLoopBindings([$binding], $this->refTo($binding));

        self::assertNull($this->tagOf($binding->getSymbol()));
    }

    private function refTo(BindingNode $binding): PhpRefNode
    {
        return new PhpRefNode($this->env, new LocalVarNode($this->env, $binding->getShadow()));
    }

    private function newOf(Symbol $class): PhpNewNode
    {
        return new PhpNewNode($this->env, new PhpClassNameNode($this->env, $class), []);
    }

    private function letBinding(string $name, AbstractNode $init): BindingNode
    {
        return new BindingNode($this->env, Symbol::create($name), Symbol::gen($name . '_'), $init);
    }

    /**
     * A reference to a local whose binding symbol carries `$tag`: the shape
     * {@see Phel\Compiler\Domain\Analyzer\TypeAnalyzer\AnalyzeSymbol} builds
     * for a reference to a tagged `let` binding or `defn` param.
     */
    private function taggedLocal(string $name, string $tag): LocalVarNode
    {
        return new LocalVarNode(
            $this->env,
            Symbol::create($name)->withMeta(Phel::map(Keyword::create('tag'), Symbol::create($tag))),
        );
    }

    /**
     * @param list<AbstractNode> $args
     */
    private function phpCall(string $fn, array $args): CallNode
    {
        return new CallNode($this->env, new PhpVarNode($this->env, $fn), $args);
    }

    private function taggedGlobalCall(string $ns, string $name, string $tag): CallNode
    {
        $globalVar = new GlobalVarNode(
            $this->env,
            $ns,
            Symbol::create($name),
            Phel::map(Keyword::create('tag'), Symbol::create($tag)),
        );

        return new CallNode($this->env, $globalVar, []);
    }

    /**
     * @param list<AbstractNode> $args
     */
    private function coreCall(string $fn, array $args): CallNode
    {
        $globalVar = new GlobalVarNode(
            $this->env,
            CompilerConstants::PHEL_CORE_NAMESPACE,
            Symbol::create($fn),
            Phel::map(),
        );

        return new CallNode($this->env, $globalVar, $args);
    }

    private function tagOf(Symbol $symbol): ?string
    {
        $meta = $symbol->getMeta();
        if (!$meta instanceof PersistentMapInterface) {
            return null;
        }

        $tag = $meta->find(Keyword::create('tag'));
        if ($tag instanceof Symbol) {
            return $tag->getName();
        }

        return is_string($tag) ? $tag : null;
    }
}

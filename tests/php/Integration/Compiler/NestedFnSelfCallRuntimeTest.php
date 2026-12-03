<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler;

use Phel\Shared\CompileOptions;

final class NestedFnSelfCallRuntimeTest extends AbstractCompilerRuntimeTestCase
{
    public function test_nested_multi_arity_fn_calls_the_outer_defn(): void
    {
        $this->compilerFacade->eval(
            '(defn nested-multi-walk [form]
               (if (vector? form)
                 (reduce (fn ([names x] (into names (nested-multi-walk x))) ([a] a)) [] form)
                 [form]))',
            new CompileOptions(),
        );

        $result = $this->compilerFacade->eval('(nested-multi-walk [1 [2 3]])', new CompileOptions());

        self::assertSame([1, 2, 3], $result->toArray());
    }

    public function test_nested_multi_arity_fn_calls_the_outer_defn_at_o2(): void
    {
        $options = new CompileOptions()->setOptimizationLevel(2);
        $this->compilerFacade->eval(
            '(defn nested-multi-walk-o2 [form]
               (if (vector? form)
                 (reduce (fn ([names x] (into names (nested-multi-walk-o2 x))) ([a] a)) [] form)
                 [form]))',
            $options,
        );

        $result = $this->compilerFacade->eval('(nested-multi-walk-o2 [1 [2 3]])', $options);

        self::assertSame([1, 2, 3], $result->toArray());
    }

    public function test_let_bound_multi_arity_fn_calls_the_outer_defn(): void
    {
        $this->compilerFacade->eval(
            '(def let-multi-walk-calls (atom 0))
             (defn let-multi-walk [form]
               (let [f (fn ([x]
                            (when (> (swap! let-multi-walk-calls inc) 100) (throw (ex-info "looped" {})))
                            (let-multi-walk x))
                           ([_ b] b))]
                 (if (vector? form) (vec (mapcat f form)) [form])))',
            new CompileOptions(),
        );

        $result = $this->compilerFacade->eval('(let-multi-walk [1 [2 3]])', new CompileOptions());

        self::assertSame([1, 2, 3], $result->toArray());
    }

    public function test_reify_method_calls_the_outer_defn(): void
    {
        $this->compilerFacade->eval(
            '(defprotocol NestedSelfStep (nested-self-step [this n]))
             (defn reify-count-up [n]
               (if (> n 3) n (nested-self-step (reify NestedSelfStep (nested-self-step [_ m] (reify-count-up (inc m)))) n)))',
            new CompileOptions(),
        );

        $result = $this->compilerFacade->eval('(reify-count-up 0)', new CompileOptions());

        self::assertSame(4, $result);
    }

    public function test_multi_arity_defn_inside_a_fn_keeps_its_self_call(): void
    {
        $compiled = $this->compilerFacade->compile(
            '((fn [] (defn inner-multi ([] (inner-multi 1)) ([n] n))))',
            new CompileOptions(),
        )->getPhpCode();

        self::assertStringContainsString('$this(1)', $compiled);
        self::assertStringNotContainsString('"inner-multi")', $compiled);
    }

    public function test_def_in_a_let_binding_named_like_the_binding_calls_the_outer_defn(): void
    {
        $this->compilerFacade->eval(
            '(def let-def-calls (atom 0))
             (defn let-def-outer [x]
               (if (> x 1)
                 :done
                 (let [x2 (defn let-def-outer.x2 [y]
                            (when (> (swap! let-def-calls inc) 100) (throw (ex-info "looped" {})))
                            (let-def-outer y))]
                   (let-def-outer.x2 (inc x)))))',
            new CompileOptions(),
        );

        $result = $this->compilerFacade->eval('(let-def-outer 0)', new CompileOptions());

        self::assertSame('done', $result->getName());
    }

    public function test_def_name_with_a_dot_does_not_shadow_the_shorter_def(): void
    {
        $this->compilerFacade->eval(
            '(defn dotted-base [x] [:base x])
             (defn dotted-base.child [x] (dotted-base x))',
            new CompileOptions(),
        );

        $result = $this->compilerFacade->eval('(dotted-base.child 1)', new CompileOptions());

        self::assertSame('base', $result->first()->getName());
    }

    public function test_single_arity_nested_fn_keeps_the_self_call_shortcut(): void
    {
        $compiled = $this->compilerFacade->compile(
            '(defn nested-single-walk [form] (map (fn [x] (nested-single-walk x)) form))',
            new CompileOptions(),
        )->getPhpCode();

        self::assertStringContainsString('$this(', $compiled);
    }
}

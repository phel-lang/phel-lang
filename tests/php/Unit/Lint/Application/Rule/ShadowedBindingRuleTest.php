<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application\Rule;

use Phel\Lint\Application\Rule\ShadowedBindingRule;
use Phel\Shared\LintRuleCodes;
use PHPUnit\Framework\Attributes\TestWith;

final class ShadowedBindingRuleTest extends RuleTestCase
{
    public function test_it_flags_shadowed_binding_in_nested_let(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [x 1] (let [x 2] x))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertSame(LintRuleCodes::SHADOWED_BINDING, $diagnostics[0]->code);
    }

    #[TestWith(['if-let'])]
    #[TestWith(['if-some'])]
    public function test_the_else_branch_does_not_see_the_name(string $form): void
    {
        $rule = new ShadowedBindingRule();

        self::assertSame([], $rule->apply($this->buildAnalysis("({$form} [v 1] v ({$form} [v 2] v 0))\n")));
        self::assertCount(1, $rule->apply($this->buildAnalysis("({$form} [v 1] ({$form} [v 2] v 0) 0)\n")));
        self::assertCount(1, $rule->apply($this->buildAnalysis("(let [v 0] ({$form} [w 1] w (let [v 2] v)))\n")));
    }

    public function test_it_does_not_flag_distinct_bindings(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [x 1] (let [y 2] (+ x y)))\n");

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_does_not_flag_a_rebind_within_the_same_binding_vector(): void
    {
        $rule = new ShadowedBindingRule();
        $let = $this->buildAnalysis("(let [x 1 x (inc x)] x)\n");
        $loop = $this->buildAnalysis("(loop [x 1 x (inc x)] x)\n");

        self::assertSame([], $rule->apply($let));
        self::assertSame([], $rule->apply($loop));
    }

    public function test_it_flags_an_outer_local_once_when_the_inner_let_rebinds_it(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [x 1] (let [x 2 x (inc x)] x))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertSame(18, $diagnostics[0]->startCol);
    }

    public function test_it_does_not_flag_a_rebind_within_the_same_for_head(): void
    {
        $rule = new ShadowedBindingRule();
        $letModifier = $this->buildAnalysis("(for [x :in [1 2] :let [y 1 y (inc y)]] y)\n");
        $headBinding = $this->buildAnalysis("(for [x :in [1 2] :let [x (inc x)]] x)\n");

        self::assertSame([], $rule->apply($letModifier));
        self::assertSame([], $rule->apply($headBinding));
    }

    public function test_it_flags_fn_param_shadowing_outer_binding(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [x 1] (fn [x] x))\n");

        self::assertNotEmpty($rule->apply($analysis));
    }

    public function test_it_does_not_treat_a_for_collection_expression_as_a_binding(): void
    {
        $rule = new ShadowedBindingRule();
        // `coll` is the collection being iterated, not a name the head binds.
        $analysis = $this->buildAnalysis("(let [coll [1 2]] (for [x :in coll] x))\n");

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_does_not_treat_a_destructured_for_collection_as_a_binding(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [form {:a 1}] (for [[k v] :pairs form] [k v]))\n");

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_flags_a_for_binding_that_shadows_an_outer_local(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [x 1] (for [x :in [1 2]] x))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'x'", $diagnostics[0]->message);
    }

    public function test_it_flags_a_for_let_modifier_binding_that_shadows(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [y 1] (for [x :in [1 2] :let [y 2]] [x y]))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'y'", $diagnostics[0]->message);
    }

    public function test_it_flags_a_for_reduce_accumulator_that_shadows(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [acc 1] (for [x :in [1 2] :reduce [acc 0]] (+ acc x)))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'acc'", $diagnostics[0]->message);
    }

    public function test_it_understands_dofor_heads_too(): void
    {
        $rule = new ShadowedBindingRule();
        $clean = $this->buildAnalysis("(let [coll [1 2]] (dofor [x :in coll] (println x)))\n");
        $shadowed = $this->buildAnalysis("(let [x 1] (dofor [x :in [1 2]] (println x)))\n");

        self::assertSame([], $rule->apply($clean));
        self::assertCount(1, $rule->apply($shadowed));
    }

    public function test_it_does_not_treat_a_foreach_collection_expression_as_a_binding(): void
    {
        $rule = new ShadowedBindingRule();
        // The trailing `coll` is what is iterated, not a name the head binds.
        $analysis = $this->buildAnalysis("(let [coll [1 2]] (foreach [x coll] (println x)))\n");

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_flags_a_foreach_binding_that_shadows_an_outer_local(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [x 1] (foreach [x [1 2]] (println x)))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'x'", $diagnostics[0]->message);
    }

    public function test_it_flags_a_shadowing_key_binding_of_a_three_element_foreach_head(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(let [k 1] (foreach [k v {:a 1}] (println k v)))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'k'", $diagnostics[0]->message);
    }

    public function test_it_does_not_flag_repeated_param_names_across_arities(): void
    {
        $rule = new ShadowedBindingRule();
        // Each arity has its own scope: the second `coll` shadows nothing.
        $analysis = $this->buildAnalysis("(defn f ([coll] coll) ([n coll] [n coll]))\n");

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_still_flags_shadowing_inside_a_later_arity_body(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(defn f ([coll] coll) ([n coll] (let [coll 1] [n coll])))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'coll'", $diagnostics[0]->message);
    }

    public function test_it_does_not_flag_a_metadata_fn_reusing_the_defn_param_names(): void
    {
        $rule = new ShadowedBindingRule();
        // The `:inline` fn is evaluated outside the defn body, so its params
        // cannot shadow the defn's own.
        $analysis = $this->buildAnalysis("(defn bit-and {:inline (fn [x y] x)} [x y] (php/& x y))\n");

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_still_flags_shadowing_inside_the_defn_body(): void
    {
        $rule = new ShadowedBindingRule();
        $analysis = $this->buildAnalysis("(defn f {:inline (fn [x] x)} [x] (let [x 2] x))\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString("'x'", $diagnostics[0]->message);
    }

    public function test_it_understands_clojure_pairs_in_a_loop_head(): void
    {
        $rule = new ShadowedBindingRule();

        $clean = $this->buildAnalysis("(let [coll [1 2]] (doseq [x coll] (println x)))\n");
        $shadowed = $this->buildAnalysis("(let [x 1] (for [x [1 2]] x))\n");

        self::assertSame([], $rule->apply($clean));
        self::assertCount(1, $rule->apply($shadowed));
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application\Rule;

use Phel\Lint\Application\Rule\RedundantDoRule;
use Phel\Shared\LintRuleCodes;

final class RedundantDoRuleTest extends RuleTestCase
{
    public function test_it_flags_do_with_zero_body_forms(): void
    {
        $rule = new RedundantDoRule();
        $analysis = $this->buildAnalysis("(do)\n");

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertSame(LintRuleCodes::REDUNDANT_DO, $diagnostics[0]->code);
    }

    public function test_it_flags_do_with_single_body_form(): void
    {
        $rule = new RedundantDoRule();
        $analysis = $this->buildAnalysis("(do 1)\n");

        self::assertCount(1, $rule->apply($analysis));
    }

    public function test_it_flags_a_do_in_a_collection(): void
    {
        $rule = new RedundantDoRule();

        foreach (['[(do 1)]', '{:a (do 1)}', '#{(do 1)}', '#{[#{(do 1)}]}'] as $source) {
            self::assertCount(1, $rule->apply($this->buildAnalysis($source . "\n")), $source);
        }
    }

    public function test_it_does_not_flag_multi_form_do(): void
    {
        $rule = new RedundantDoRule();
        $analysis = $this->buildAnalysis("(do 1 2 3)\n");

        self::assertSame([], $rule->apply($analysis));
    }
}

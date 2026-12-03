<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler;

use Phel\Shared\CompileOptions;

/**
 * Each form of a top-level `do` compiles and runs before the next one, as in
 * Clojure, so a macro defined in one form expands in the next (#3958).
 */
final class TopLevelDoRuntimeTest extends AbstractCompilerRuntimeTestCase
{
    public function test_eval_returns_the_last_form_after_running_the_earlier_ones(): void
    {
        $result = $this->compilerFacade->eval('(do (defmacro tld-eval-m [] :x) (tld-eval-m))', new CompileOptions());

        self::assertSame('x', $result->getName());
    }

    public function test_compile_runs_each_form_before_analyzing_the_next(): void
    {
        $code = $this->compilerFacade->compile('(do (def tld-n 1) (defmacro tld-m [] tld-n) (def tld-v (tld-m)))', new CompileOptions())->getPhpCode();

        self::assertStringContainsString('"tld-v",' . "\n" . '  1,', $code);
    }

    public function test_a_do_in_an_untaken_top_level_branch_never_runs(): void
    {
        $result = $this->compilerFacade->eval(
            '(def tld-hits (atom 0)) (when false (swap! tld-hits inc) 1) (if false (do (swap! tld-hits inc) 1) 2) @tld-hits',
            new CompileOptions(),
        );

        self::assertSame(0, $result);
    }

    public function test_a_do_in_an_untaken_top_level_branch_is_not_compiled_as_top_level(): void
    {
        $code = $this->compilerFacade->compile('(when (php/is_int "x") (println "never") 1)', new CompileOptions())->getPhpCode();

        self::assertStringStartsWith('if (', trim($code));
        self::assertGreaterThan(strpos($code, 'if ('), strpos($code, '"never"'));
    }

    public function test_a_do_inside_an_expression_still_compiles_as_one_unit(): void
    {
        $result = $this->compilerFacade->eval('(let [x 1] (do (inc x) (+ x 2)))', new CompileOptions());

        self::assertSame(3, $result);
    }
}

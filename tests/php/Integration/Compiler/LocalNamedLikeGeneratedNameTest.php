<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler;

use Generator;
use Phel;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\CompileOptions;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_replace;

/**
 * Each form binds a user local named like the PHP variable the compiler
 * generates next, with the generated-name counter reset as in the fixtures.
 */
final class LocalNamedLikeGeneratedNameTest extends AbstractCompilerRuntimeTestCase
{
    #[DataProvider('providerForms')]
    public function test_a_user_local_keeps_its_own_php_variable(string $form, mixed $expected, int $level): void
    {
        $form = str_replace('LEVEL', (string) $level, $form);

        Symbol::resetGen();
        $result = $this->compilerFacade->eval(
            $form,
            new CompileOptions()->setSource('generated-name-probe')->setOptimizationLevel($level),
        );

        self::assertSame($expected, $result);
    }

    public static function providerForms(): Generator
    {
        foreach ([0, 2] as $level) {
            yield 'consecutive suffixes after munging -O' . $level => [
                '((fn [o_1 o-2] (let [o 5] (php/array o o_1 o-2))) 7 8)',
                [5, 7, 8],
                $level,
            ];

            yield 'destructuring default reads prior parameter -O' . $level => [
                '((fn [d_1 {:keys [x] :or {x d_1}}] x) 7 {})',
                7,
                $level,
            ];

            yield 'reserved name beside numbered parameter -O' . $level => [
                '((fn [__phel_2 y_1] (php/array __phel_2 y_1)) 11 22)',
                [11, 22],
                $level,
            ];

            yield 'fn param, let rebinds its prefix -O' . $level => [
                '((fn [^string o_1] (let [o (php/array 1 2)] (php/array (count o) o_1))) "abcdef")',
                [2, 'abcdef'],
                $level,
            ];

            yield 'hyphenated fn param -O' . $level => [
                '((fn [o-1] (let [o 5] (php/array o o-1))) 7)',
                [5, 7],
                $level,
            ];

            yield 'fn param captured by an inner fn -O' . $level => [
                '((fn [o_1] (let [o 5] ((fn [] (php/array o o_1))))) 7)',
                [5, 7],
                $level,
            ];

            yield 'rest param -O' . $level => [
                '((fn [& xs_1] (let [xs 5] (php/array xs (count xs_1)))) 7 8)',
                [5, 2],
                $level,
            ];

            yield 'param rebound by recur -O' . $level => [
                '((fn [s_1 k] (if (php/=== k 0) s_1 (recur (php/. s_1 "x") (php/- k 1)))) "" 3)',
                'xxx',
                $level,
            ];

            yield 'int param promoted by recur -O' . $level => [
                '((fn [^int n_1 k] (if (php/=== k 0) (zero? n_1) (recur (php/- (php// n_1 2) 0.5) (php/- k 1)))) 1 1)',
                true,
                $level,
            ];

            yield 'named fn self name -O' . $level => [
                '((fn f_1 [n] (let [f (php/+ n 100)] (if (php/=== n 0) f (f_1 (php/- n 1))))) 2)',
                100,
                $level,
            ];

            yield 'argument of a type predicate -O' . $level => [
                '((fn [__phel_subject __subject] (php/array (vector? (identity 1)) __phel_subject __subject)) 7 8)',
                [false, 7, 8],
                $level,
            ];

            yield 'method call receiver temp -O' . $level => [
                '((fn [target_1] (.format (\DateTime. "2020-01-01") "Y") target_1) "!")',
                '!',
                $level,
            ];

            yield 'reduce loop temps -O' . $level => [
                '((fn [reduce_fn_2] (let [v [1 2 3]] (reduce + reduce_fn_2 v))) 10)',
                16,
                $level,
            ];

            yield 'struct field read in a method -O' . $level => [
                '(ns local-probeLEVEL) (do (definterface ProbeLEVEL (probe [this]))'
                . ' (defstruct probe-pointLEVEL [x_4] ProbeLEVEL (probe [this] (let [x (php/+ x_4 1)] (php/+ x x_4))))'
                . ' (probe (probe-pointLEVEL 3)))',
                7,
                $level,
            ];
        }
    }

    public function test_macro_can_introduce_a_numbered_parameter(): void
    {
        $this->compilerFacade->eval("(defmacro numbered-param [] '(fn [o_1] (let [o 5] (php/array o o_1))))");
        Symbol::resetGen();
        self::assertSame([5, 7], $this->compilerFacade->eval('((numbered-param) 7)'));
    }

    public function test_macro_parameter_does_not_hide_an_earlier_capture(): void
    {
        $this->compilerFacade->eval("(defmacro late-param [] '(fn [o_1] (php/array o o_1)))");
        Symbol::resetGen();
        self::assertSame([5, 7], $this->compilerFacade->eval('(let [o 5] ((late-param) 7))'));
    }

    public function test_short_function_avoids_capturing_its_placeholder(): void
    {
        foreach (['__short_fn_1_1', '__phel_short_fn_1_1'] as $name) {
            Symbol::resetGen();
            self::assertSame([7, 9], $this->compilerFacade->eval("((fn [{$name}] (#(php/array % {$name}) 7)) 9)"));
        }
    }

    public function test_auto_gensym_does_not_hide_a_caller_local(): void
    {
        $this->compilerFacade->eval('(defmacro with-tmp [& body] `(let [x# 7] ~@body))');
        self::assertSame(5, $this->compilerFacade->eval('((fn [x__1] (with-tmp x__1)) 5)'));
    }

    public function test_a_generated_and_written_parameter_can_share_a_spelling(): void
    {
        $this->compilerFacade->eval(
            "(defmacro two-params [] (let [g (gensym \"o\") u (symbol (name g))] (list 'fn [g u] (list 'php/array g u))))",
        );
        self::assertSame([1, 2], $this->compilerFacade->eval('((two-params) 1 2)'));
    }

    public function test_a_reserved_self_name_survives_a_local_binding(): void
    {
        $fn = $this->compilerFacade->eval('(fn __phel_local_1 [n] (let [x (php/+ n 1)] (php/array x __phel_local_1)))');
        self::assertSame([2, $fn], $fn(1));
    }

    public function test_a_generated_self_name_is_distinct_from_a_user_parameter(): void
    {
        $this->compilerFacade->eval(
            '(defmacro self-and-param [] (let [g (gensym "f") u (symbol (name g))]'
            . " (list 'fn g [u] (list 'if (list 'php/=== u 0) 5 (list g 0)))))",
        );
        self::assertSame(5, $this->compilerFacade->eval('((self-and-param) 2)'));
    }

    public function test_a_generated_reference_parameter_writes_to_the_caller(): void
    {
        $this->compilerFacade->eval(
            "(defmacro setter [] (let [g (with-meta (gensym \"p\") {:by-ref true})] (list 'fn [g] (list 'php/aset g 0 7))))",
        );
        $fn = $this->compilerFacade->eval('(setter)');
        $value = [0];
        $fn($value);
        self::assertSame([7], $value);
    }

    public function test_method_accepts_the_original_named_argument(): void
    {
        $probe = $this->compilerFacade->eval(
            '(ns local-named-argument) (definterface Probe (takeValue [this arg_1]))'
            . ' (defstruct point [] Probe (takeValue [this arg_1] (let [arg 5] (php/+ arg arg_1))))'
            . ' (point)',
        );

        self::assertSame(12, $probe->takeValue(arg_1: 7));
    }

    public function test_receiver_temp_leaves_caller_reference_alone(): void
    {
        $fn = $this->compilerFacade->eval('(fn [n_2 ^:by-ref target_1] (.format (\DateTime. "2020-01-01") "Y") target_1)');
        $value = 'unchanged';
        $fn(0, $value);
        self::assertSame('unchanged', $value);
    }

    public function test_update_lowering_temps_leave_a_param_named_like_them_alone(): void
    {
        Symbol::resetGen();
        $result = $this->compilerFacade->eval(
            '((fn [ds_3 n] (update {:a 1} :a (fn [v x] (php/+ v x)) ds_3)) 10 0)',
            new CompileOptions()->setSource('generated-name-update')->setOptimizationLevel(2),
        );

        self::assertTrue(Phel::map(Keyword::create('a'), 11)->equals($result));
    }

    public function test_a_param_keeps_its_type_hint(): void
    {
        foreach ([0, 2] as $level) {
            Symbol::resetGen();
            $php = $this->compilerFacade->compile(
                '(fn [^string o_1] (let [o (php/array 1 2)] (count o)))',
                new CompileOptions()->setSource('generated-name-type')->setOptimizationLevel($level),
            )->getPhpCode();

            self::assertStringContainsString('function(string $o_1)', $php, 'level ' . $level);
            self::assertStringNotContainsString('$o_1 =', $php, 'level ' . $level);
        }
    }
}

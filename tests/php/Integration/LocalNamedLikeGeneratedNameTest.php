<?php

declare(strict_types=1);

namespace PhelTest\Integration;

use Generator;
use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\CompileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_replace;

/**
 * Each form binds a user local named like the PHP variable the compiler
 * generates next, with the generated-name counter reset as in the fixtures.
 */
final class LocalNamedLikeGeneratedNameTest extends TestCase
{
    private CompilerFacade $compilerFacade;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        new BuildFacade()->compileFile(
            __DIR__ . '/../../../src/phel/core.phel',
            tempnam(sys_get_temp_dir(), 'phel-core'),
        );
        $this->compilerFacade = new CompilerFacade();
    }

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

            yield 'renamed param rebound by recur -O' . $level => [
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
                '(do (definterface ProbeLEVEL (probe [this]))'
                . ' (defstruct probe-pointLEVEL [x_4] ProbeLEVEL (probe [this] (let [x (php/+ x_4 1)] (php/+ x x_4))))'
                . ' (probe (probe-pointLEVEL 3)))',
                7,
                $level,
            ];
        }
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

    public function test_a_renamed_param_keeps_its_type_hint(): void
    {
        foreach ([0, 2] as $level) {
            Symbol::resetGen();
            $php = $this->compilerFacade->compile(
                '(fn [^string o_1] (let [o (php/array 1 2)] (count o)))',
                new CompileOptions()->setSource('generated-name-type')->setOptimizationLevel($level),
            )->getPhpCode();

            self::assertMatchesRegularExpression('/function\(string \$\w+\)/', $php, 'level ' . $level);
            self::assertStringNotContainsString('$o_1 ', $php, 'level ' . $level);
        }
    }
}

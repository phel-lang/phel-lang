<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Symbol;
use Phel\Shared\CompileOptions;
use Phel\Shared\Exceptions\CompilerException;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

final class StaticTypeCheckerTest extends TestCase
{
    use RemoveDirTrait;

    private static string $projectDir;

    private CompilerFacade $compilerFacade;

    public static function setUpBeforeClass(): void
    {
        self::$projectDir = sys_get_temp_dir() . '/phel-static-type-checker-' . uniqid();
        mkdir(self::$projectDir);

        try {
            Phel::bootstrap(self::$projectDir);
            Symbol::resetGen();
            GlobalEnvironmentSingleton::initializeNew();
            new BuildFacade()->compileFile(
                __DIR__ . '/../../../../../../src/phel/core.phel',
                self::$projectDir . '/core.php',
            );
        } catch (Throwable $throwable) {
            self::tearDownAfterClass();

            throw $throwable;
        }
    }

    public static function tearDownAfterClass(): void
    {
        Phel::bootstrap(__DIR__);
        $projectDir = self::$projectDir;
        self::removeDirTree($projectDir);
        // The build cache saves its index at shutdown, which recreates the dir.
        register_shutdown_function(static fn() => self::removeDirTree($projectDir));
    }

    protected function setUp(): void
    {
        GlobalEnvironmentSingleton::getInstance()->setNs('user');
        Symbol::resetGen();
        $this->compilerFacade = new CompilerFacade();
    }

    public function test_call_site_arg_type_mismatch_raises_diagnostic(): void
    {
        $this->expectExceptionMessageMatches(
            "/Arg #1 to 'add' has type 'string' but param is tagged 'int'/",
        );
        $this->compile('(defn ^int add [^int x ^int y] (php/+ x y))(add "x" 1)');
    }

    public function test_call_site_arg_type_match_compiles_without_error(): void
    {
        $php = $this->compile('(defn ^int add [^int x ^int y] (php/+ x y))(add 1 2)');
        self::assertStringContainsString('add', $php);
    }

    public function test_untagged_param_is_unchecked(): void
    {
        // Body returns its first arg verbatim — no `+`-on-string runtime
        // surprise; the assertion is that the analyzer accepts the call
        // without throwing despite the type-shape mismatch a tagged
        // version would have caught.
        $php = $this->compile('(defn pick-first [x y] x)(pick-first "x" 1)');
        self::assertStringContainsString('pick-first', $php);
    }

    public function test_recur_arg_type_mismatch_raises_diagnostic(): void
    {
        $this->expectExceptionMessageMatches(
            "/'recur arg #1 has type 'string' but param '\w+' is tagged 'int'/",
        );
        $this->compile('(loop [^int i 0] (recur "x"))');
    }

    public function test_return_type_literal_mismatch_raises_diagnostic(): void
    {
        $this->expectExceptionMessageMatches(
            "/Fn return type 'int' is incompatible with tail expression of type 'string'/",
        );
        $this->compile('(fn ^int [] "wrong")');
    }

    public function test_return_type_compatible_literal_compiles(): void
    {
        $php = $this->compile('(fn ^int [] 42)');
        self::assertStringContainsString('return 42', $php);
    }

    public function test_nullable_return_accepts_nil_branch(): void
    {
        $php = $this->compile('(fn ^"?int" [^int x] (if (php/< x 0) nil x))');
        self::assertStringContainsString('?int', $php);
    }

    public function test_never_return_rejects_concrete_value(): void
    {
        $this->expectExceptionMessageMatches(
            "/Fn return type 'never' is incompatible with tail expression of type 'int'/",
        );
        $this->compile('(fn ^never [] 1)');
    }

    public function test_void_return_rejects_concrete_value(): void
    {
        $this->expectExceptionMessageMatches(
            "/Fn return type 'void' is incompatible with tail expression of type 'string'/",
        );
        $this->compile('(fn ^void [] "x")');
    }

    public function test_void_return_accepts_nil_tail_and_empty_body(): void
    {
        self::assertStringContainsString('): void', $this->compile('(fn ^void [] nil)'));
        self::assertStringContainsString('): void', $this->compile('(fn ^void [])'));
    }

    public function test_null_return_rejects_concrete_value(): void
    {
        $this->expectExceptionMessageMatches(
            "/Fn return type 'null' is incompatible with tail expression of type 'int'/",
        );
        $this->compile('(fn ^null [] 1)');
    }

    #[TestWith(['(defn next-one [x] (php/+ x 1)) (next-one 1.5)'])]
    #[TestWith(['(defn small? [x] (php/< x 10)) (small? "3")'])]
    #[TestWith(['(defn shout [x] (php/. x "!")) (shout 1)'])]
    #[TestWith(['(defn size [x] (php/count x)) (size [1 2])'])]
    #[TestWith(['(defn big? [x] (> x 100.0)) (big? 7)'])]
    #[TestWith(['(defn half [x] (* x 0.5)) (half 1/2)'])]
    #[TestWith(['(defn repeated [x] (php/str_repeat x 2)) (repeated 5)'])]
    public function test_a_parameter_gets_no_type_from_its_use(string $source): void
    {
        self::assertStringContainsString('__invoke($x)', $this->compile($source));
    }

    #[TestWith(['(defn user [id] {:id id})', 0, false])]
    #[TestWith(['(defn user [id] {:id id})', 1, false])]
    #[TestWith(['(defn user [id] {:id id})', 2, true])]
    #[TestWith(['(defn ^:redef user [id] {:id id})', 2, false])]
    #[TestWith(['(defn ^:dynamic user [id] {:id id})', 2, false])]
    #[TestWith(['(ns phel.walk) (defn user [id] {:id id})', 0, true])]
    #[TestWith(['(ns phel.some-package) (defn user [id] {:id id})', 0, false])]
    public function test_callers_learn_an_inferred_return_type_when_the_function_stays(string $source, int $level, bool $isKnown): void
    {
        $php = $this->compile($source, $level);

        self::assertStringContainsString('__invoke($id): \Phel\Lang\Collections\Map\PersistentMapInterface {', $php);
        self::assertSame($isKnown, str_contains($php, 'Keyword::create("tag")'));
    }

    public function test_a_declared_type_wins_over_the_use(): void
    {
        $this->expectExceptionMessageMatches(
            "/Arg #1 to 'tag-wins' has type 'string' but param is tagged 'int'/",
        );
        $this->compile('(defn tag-wins [^int x] (php/. x "!"))(tag-wins "x")');
    }

    #[TestWith(['(defn literal-in-let ^int [] (let [x 1] "a"))'])]
    #[TestWith(['(defn literal-in-if ^int [x] (if x "a" "b"))'])]
    #[TestWith(['(defn takes-text [^string s] s) (takes-text (+ 1 2))'])]
    public function test_a_literal_of_the_source_is_checked_at_every_level(string $source): void
    {
        foreach ([0, 2] as $level) {
            try {
                $this->compile($source, $level);
                self::fail('Compiled at level ' . $level);
            } catch (CompilerException $exception) {
                self::assertStringContainsString('type', $exception->getMessage());
            }
        }
    }

    public function test_an_inlined_call_is_no_literal_of_the_source(): void
    {
        $php = $this->compile('(defn area [w h] (* w (+ h 1))) (defn label ^string [] (area 3 4))', 2);

        self::assertStringContainsString('return 15;', $php);
    }

    private function compile(string $source, int $level = 0): string
    {
        BuildFacade::enableBuildMode();
        try {
            return $this->compilerFacade
                ->compile($source, new CompileOptions()->setOptimizationLevel($level))
                ->getPhpCode();
        } finally {
            BuildFacade::disableBuildMode();
        }
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Evaluator\Exceptions\EvaluatedCodeException;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Printer\Printer;
use Phel\Shared\ReplConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use SplObjectStorage;

use function array_pop;
use function is_array;
use function is_object;
use function ksort;

final class DefnSideTableTest extends AbstractCompilerRuntimeTestCase
{
    #[DataProvider('sourceSignatures')]
    public function test_function_metadata_keeps_source_parameter_names(string $source, string $name, string $arglists): void
    {
        $this->compilerFacade->compile($source, new CompileOptions());

        $meta = Phel::getDefinitionMetaData('user', $name);

        self::assertNotNull($meta);
        self::assertSame($arglists, Printer::readable()->print($meta->find(Keyword::create('arglists'))));
        self::assertNull($meta->find(Keyword::create('doc')), 'No docstring means no :doc');
        self::assertNull($meta->find('arglists'), 'The old string key is gone');
    }

    public static function sourceSignatures(): iterable
    {
        yield 'munged collision' => [
            '(defn source-names-munged [a-b a_b] (+ a-b a_b))',
            'source-names-munged',
            '([a-b a_b])',
        ];
        yield 'reserved local' => [
            '(defn source-names-reserved [__phel_this this] [__phel_this this])',
            'source-names-reserved',
            '([__phel_this this])',
        ];
        yield 'destructuring and variadic' => [
            '(defn source-names-destructured [a-b a_b [head & tail] & rest] [a-b a_b head tail rest])',
            'source-names-destructured',
            '([a-b a_b [head & tail] & rest])',
        ];
        yield 'renamed variadic binding' => [
            '(defn source-names-rest [a-b & a_b] a_b)',
            'source-names-rest',
            '([a-b & a_b])',
        ];
        yield 'shadowed binding' => [
            '(defn source-names-shadowed [x x] x)',
            'source-names-shadowed',
            '([x x])',
        ];
        yield 'superglobal binding' => [
            '(defn source-names-superglobal [_GET] _GET)',
            'source-names-superglobal',
            '([_GET])',
        ];
        yield 'multiple arities' => [
            '(defn source-names-multi ([a-b a_b] a-b) ([__phel_this this more] this))',
            'source-names-multi',
            '([a-b a_b] [__phel_this this more])',
        ];
        yield 'macro implicit parameters' => [
            '(defmacro source-names-macro [a-b a_b] nil)',
            'source-names-macro',
            '([a-b a_b])',
        ];
    }

    public function test_defn_registers_fn_node_on_global_environment(): void
    {
        $this->compilerFacade->compile(
            '(defn identity-fn [x] x)',
            new CompileOptions()->setOptimizationLevel(2),
        );

        $node = self::$globalEnv->getDefFnNode('user', Symbol::create('identity-fn'));

        self::assertNotNull($node);
        self::assertCount(1, $node->getParams());
        self::assertSame('x', $node->getParams()[0]->getName());
    }

    #[DataProvider('functionsNoCallCanInline')]
    public function test_a_function_no_call_can_inline_is_not_kept(string $source, string $name, int $level): void
    {
        $this->compilerFacade->compile($source, new CompileOptions()->setOptimizationLevel($level));

        self::assertNull(self::$globalEnv->getDefFnNode('user', Symbol::create($name)));
    }

    public static function functionsNoCallCanInline(): iterable
    {
        yield 'below the level that inlines' => ['(defn not-kept-level [x] x)', 'not-kept-level', 1];
        yield 'a side effect' => ['(defn not-kept-effect [x] (println x))', 'not-kept-effect', 2];
        yield 'a loop' => ['(defn not-kept-loop [x] (if (pos? x) (recur (dec x)) x))', 'not-kept-loop', 2];
        yield 'any number of arguments' => ['(defn not-kept-variadic [& xs] xs)', 'not-kept-variadic', 2];
    }

    /**
     * A later call would inline the body of the first definition.
     */
    #[DataProvider('redefinitions')]
    public function test_a_redefinition_drops_the_kept_function(string $redefinition, int $level): void
    {
        $name = Symbol::create('kept-then-redefined');
        $inlining = new CompileOptions()->setOptimizationLevel(2);

        // Only an interactive prompt takes a second definition of a name.
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            $this->compilerFacade->compile('(defn kept-then-redefined [x] (+ x 1))', $inlining);
            self::assertNotNull(self::$globalEnv->getDefFnNode('user', $name));

            $this->compilerFacade->compile($redefinition, new CompileOptions()->setOptimizationLevel($level));
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, false);
        }

        self::assertNull(self::$globalEnv->getDefFnNode('user', $name));
        self::assertSame(20, $this->compilerFacade->eval('(kept-then-redefined 2)', $inlining));
    }

    public static function redefinitions(): iterable
    {
        yield 'by a function with a side effect' => ['(defn kept-then-redefined [x] (php/strlen "") (* x 10))', 2];
        yield 'at a level that inlines nothing' => ['(defn kept-then-redefined [x] (* x 10))', 0];
        yield 'by another value' => ['(def kept-then-redefined (partial * 10))', 2];
    }

    /**
     * Both branches are analysed and one runs, so the last body analysed may
     * belong to a definition that never took effect.
     */
    #[DataProvider('definitionsThatMayNotRun')]
    public function test_a_definition_that_may_not_run_is_not_kept(string $source, string $name): void
    {
        $inlining = new CompileOptions()->setOptimizationLevel(2);
        $this->compilerFacade->compile($source, $inlining);

        self::assertNull(self::$globalEnv->getDefFnNode('user', Symbol::create($name)));
        self::assertSame(2, $this->compilerFacade->eval('(' . $name . ' 1)', $inlining));
    }

    public static function definitionsThatMayNotRun(): iterable
    {
        yield 'in both branches of an if' => [
            '(if (php/function_exists "strlen") (defn either-branch [x] (+ x 1)) (defn either-branch [x] (+ x 100)))',
            'either-branch',
        ];
        yield 'in a function' => [
            '(defn define-later [] (defn defined-later [x] (+ x 1))) (define-later)',
            'defined-later',
        ];
        yield 'a defonce, which keeps an earlier value' => [
            '(defonce only-once (fn [x] (+ x 1))) (defonce only-once (fn [x] (+ x 100)))',
            'only-once',
        ];
    }

    public function test_a_definition_that_fails_leaves_the_calls_to_the_earlier_one(): void
    {
        $inlining = new CompileOptions()->setOptimizationLevel(2);

        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            $this->compilerFacade->eval('(defn fails-the-second-time [x] (+ x 1))', $inlining);
            try {
                $this->compilerFacade->eval('(let [y (php/intdiv 1 0)] (defn fails-the-second-time [x] (+ x 100)))', $inlining);
                self::fail('the second form divides by zero before it defines anything');
            } catch (EvaluatedCodeException) {
            }
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, false);
        }

        self::assertSame(2, $this->compilerFacade->eval('(fails-the-second-time 1)', $inlining));
    }

    /**
     * The body of the new definition calls itself, and not the one it replaces.
     */
    public function test_a_recursive_redefinition_calls_itself(): void
    {
        $inlining = new CompileOptions()->setOptimizationLevel(2);

        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        try {
            $this->compilerFacade->eval('(defn grows [x] (+ x 1))', $inlining);
            $this->compilerFacade->eval('(defn grows [x] (if (> x 10) x (grows (* x 2))))', $inlining);
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, false);
        }

        self::assertSame(16, $this->compilerFacade->eval('(grows 1)', $inlining));
    }

    public function test_a_defonce_that_takes_effect_replaces_the_kept_function(): void
    {
        $this->compilerFacade->compile(
            '(ns removedonce) (defn f [x] (+ x 1)) (remove-ns "removedonce") (defonce f (fn [x] (+ x 100))) (def result (f 1))',
            new CompileOptions()->setOptimizationLevel(2),
        );

        self::assertSame(101, Phel::getDefinition('removedonce', 'result'));
    }

    public function test_a_compile_that_runs_nothing_keeps_the_functions_of_its_forms(): void
    {
        $source = '(do (defn only-emitted [x] (+ x 1)) (def calls-only-emitted (fn [y] (only-emitted y))))';
        $lookup = '"only-emitted")';

        $dispatching = $this->compilerFacade->compile($source, new CompileOptions()->setEmitOnly(true));
        self::assertStringContainsString($lookup, $dispatching->getPhpCode());

        $inlining = $this->compilerFacade->compile($source, new CompileOptions()->setOptimizationLevel(2)->setEmitOnly(true));
        self::assertStringNotContainsString($lookup, $inlining->getPhpCode());
    }

    /**
     * PHP's cycle collector walks everything alive each time it runs. With the
     * trees of all compiled functions among it, half the time of a cold test
     * run went there.
     */
    public function test_a_compile_that_inlines_nothing_keeps_no_syntax_tree_alive(): void
    {
        $before = $this->syntaxNodesReachableFrom(self::$globalEnv);

        $this->compilerFacade->compile(<<<'PHEL_WRAP'
        (defn keeps-nothing [x & more] (let [y (inc x)] (if (pos? y) (fn [z] (loop [i z] (if (< i y) (recur (inc i)) i))) {:y [y more]})))
        (defn keeps-nothing-either ([a] (keeps-nothing a)) ([a b] (try (php/intdiv a b) (catch \Throwable e (throw e)))))
        (defmacro keeps-no-macro [form] `(do ~form nil))
        (def keeps-no-value (keeps-no-macro (keeps-nothing-either 1)))
        PHEL_WRAP, new CompileOptions());

        self::assertSame($before, $this->syntaxNodesReachableFrom(self::$globalEnv));

        $this->compilerFacade->compile(
            '(defn keeps-nothing-at-two [x] (println (loop [i x] (if (pos? i) (recur (dec i)) i))))',
            new CompileOptions()->setOptimizationLevel(2),
        );

        self::assertSame($before, $this->syntaxNodesReachableFrom(self::$globalEnv));
    }

    public function test_def_with_literal_init_does_not_populate_side_table(): void
    {
        $this->compilerFacade->compile(
            '(def some-const 42)',
            new CompileOptions(),
        );

        self::assertNull(self::$globalEnv->getDefFnNode('user', Symbol::create('some-const')));
    }

    public function test_unknown_symbol_returns_null(): void
    {
        self::assertNull(self::$globalEnv->getDefFnNode('user', Symbol::create('never-defined')));
    }

    /**
     * @return array<class-string, int> how many nodes and node environments, by class
     */
    private function syntaxNodesReachableFrom(object $root): array
    {
        $seen = new SplObjectStorage();
        $nodes = [];
        $pending = [$root];
        while ($pending !== []) {
            $value = array_pop($pending);
            if (is_object($value)) {
                if ($seen->offsetExists($value)) {
                    continue;
                }

                $seen->offsetSet($value);
                if ($value instanceof AbstractNode || $value instanceof NodeEnvironmentInterface) {
                    $nodes[$value::class] = ($nodes[$value::class] ?? 0) + 1;
                }

                $value = (array) $value;
            }

            foreach ($value as $child) {
                if (is_object($child) || is_array($child)) {
                    $pending[] = $child;
                }
            }
        }

        ksort($nodes);

        return $nodes;
    }
}

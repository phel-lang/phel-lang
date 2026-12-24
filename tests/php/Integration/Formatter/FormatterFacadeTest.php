<?php

declare(strict_types=1);

namespace PhelTest\Integration\Formatter;

use Generator;
use Phel\Formatter\FormatterFactory;
use Phel\Lang\Symbol;
use Phel\Phel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function sprintf;

final class FormatterFacadeTest extends TestCase
{
    private FormatterFactory $formatterFactory;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Symbol::resetGen();
        $this->formatterFactory = new FormatterFactory();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tagged_literals(): iterable
    {
        yield 'numeric custom tag' => ["(def x #phel/foo 1)\n"];
        yield 'instant' => ["(def x #inst \"2020-01-01\")\n"];
        yield 'uuid without gap' => ["(def x #uuid\"abc\")\n"];
        yield 'php array' => ["(def x #php [1 2])\n"];
        yield 'nested tags' => ["(def x #outer #inner 1)\n"];
        yield 'comment gap' => ["(def x #phel/foo ; preserve this\n  1)\n"];
        yield 'comma gap' => ["(def x #phel/foo , 1)\n"];
        yield 'tab gap' => ["(def x #phel/foo\t1)\n"];
    }

    #[DataProvider('tagged_literals')]
    public function test_tagged_literals_preserve_trivia_and_format_idempotently(string $source): void
    {
        $formatter = $this->formatterFactory->createFormatter();
        $formatted = $formatter->format($source);

        self::assertSame($source, $formatted);
        self::assertSame($formatted, $formatter->format($formatted));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forms_that_change_in_2_0(): iterable
    {
        yield 'comment' => ["(comment\n (f 1))\n"];
        yield 'future' => ["(future\n (f 1))\n"];
        yield 'with-out-str' => ["(with-out-str\n (f 1))\n"];
        yield 'cond->' => ["(cond-> x\n        a (f))\n"];
        yield 'cond->>' => ["(cond->> x\n         a (f))\n"];
        yield 'doto' => ["(doto x\n      (.f 1))\n"];
        yield 'match' => ["(match x\n       1 2)\n"];
        yield 'testing' => ["(testing \"a\"\n         (is b))\n"];
        yield 'while' => ["(while x\n       (f 1))\n"];
        yield 'are' => ["(are [x y] (= x y)\n     1 1)\n"];
        yield 'as->' => ["(as-> x $\n      (f $))\n"];
        yield 'deftype' => ["(deftype P [x]\n         Object)\n"];
        yield 'use-fixtures' => ["(use-fixtures :each\n              f)\n"];
        yield 'method body' => ["(extend-type P\n  Q\n  (area [this]\n        (f this)))\n"];
        yield 'function in letfn' => ["(letfn [(g [x]\n           (h x))]\n  (g 1))\n"];
        yield 'with- name' => ["(with-db conn\n         (f 1))\n"];
        yield 'def name' => ["(defroute home\n          (f 1))\n"];
    }

    /**
     * A new indent rule for one of them reformats existing projects: see ADR 0026.
     */
    #[DataProvider('forms_that_change_in_2_0')]
    public function test_a_form_keeps_its_layout_in_1_x(string $source): void
    {
        self::assertSame($source, $this->formatterFactory->createFormatter()->format($source));
    }

    public function test_a_keyword_behind_an_alias_does_not_stop_the_formatter(): void
    {
        $formatted = $this->formatterFactory
            ->createFormatter()
            ->format("(ns app.main\n  (:require phel.string :as s))\n\n(defn f []\n::s/key)\n");

        self::assertSame("(ns app.main\n  (:require phel.string :as s))\n\n(defn f []\n  ::s/key)\n", $formatted);
    }

    public function test_shebang_and_quoted_shebang_text_are_preserved_idempotently(): void
    {
        $source = "#!/usr/bin/env phel\n(ns shebang-script)\n(println \"#! is text\")\n";
        $formatter = $this->formatterFactory->createFormatter();
        $formatted = $formatter->format($source);

        self::assertSame($source, $formatted);
        self::assertSame($formatted, $formatter->format($formatted));
    }

    public static function unicode_columns(): iterable
    {
        yield 'accented binding' => [
            "(let [é 1\nbbbb 2] é)\n",
            "(let [é    1\n      bbbb 2] é)\n",
        ];
        yield 'long accented binding' => [
            "(let [ñandú 1\nbb 2]\n(+ ñandú bb))\n",
            "(let [ñandú 1\n      bb    2]\n  (+ ñandú bb))\n",
        ];
        yield 'CJK declaration' => [
            "(def 日本語 {:a 1\n:b 2})\n",
            "(def 日本語 {:a 1\n          :b 2})\n",
        ];
        yield 'supplementary nested call' => [
            "(é (日本語😀 x\ny))\n",
            "(é (日本語😀 x\n         y))\n",
        ];
    }

    #[DataProvider('unicode_columns')]
    public function test_unicode_columns_format_to_literal_output_and_stay_stable(string $source, string $expected): void
    {
        $formatter = $this->formatterFactory->createFormatter();
        $formatted = $formatter->format($source);

        self::assertSame($expected, $formatted);
        self::assertSame($formatted, $formatter->format($formatted));
    }

    #[DataProvider('ignored_forms')]
    public function test_an_ignored_form_keeps_its_text(string $source, string $expected): void
    {
        $formatter = $this->formatterFactory->createFormatter();
        $formatted = $formatter->format($source);

        self::assertSame($expected, $formatted);
        self::assertSame($formatted, $formatter->format($formatted));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ignored_forms(): iterable
    {
        yield 'two in a row' => ["(def x [1 #_ #_ 2 3 4])\n", "(def x [1 #_ #_ 2 3 4])\n"];
        yield 'a note in between' => ["(def x 1)\n#_ ; not yet\n(def y 2)\n", "(def x 1)\n#_ ; not yet\n(def y 2)\n"];
        yield 'between a key and its value' => [
            "(cond a #_old 1\nlonger #_ #_ x y 2)\n",
            "(cond a #_old 1\n      longer #_ #_ x y 2)\n",
        ];
        yield 'in a binding' => [
            "(let [a #_(f) 1\nlonger 2]\na)\n",
            "(let [a #_(f) 1\n      longer 2]\n  a)\n",
        ];
    }

    public function test_a_conditional_without_a_branch_for_phel_does_not_end_the_line(): void
    {
        $formatted = $this->formatterFactory
            ->createFormatter()
            ->format("(cond\n  (or a #?(:clj b) c) 1\n  longer 2)\n\n(foo #?(:clj 1) a\nb)\n");

        self::assertSame("(cond\n  (or a #?(:clj b) c) 1\n  longer              2)\n\n(foo #?(:clj 1) a\n                b)\n", $formatted);
    }

    public function test_a_value_over_two_lines_is_right_at_once(): void
    {
        $formatter = $this->formatterFactory->createFormatter();
        $formatted = $formatter->format("(let [a (foo 1\n2)\nlonger 3]\na)\n");

        self::assertSame("(let [a      (foo 1\n                  2)\n      longer 3]\n  a)\n", $formatted);
        self::assertSame($formatted, $formatter->format($formatted));
    }

    #[DataProvider('providerIndent')]
    #[DataProvider('providerReformatted')]
    #[DataProvider('providerRemoveTrailingWhitespaceRule')]
    #[DataProvider('providerRemoveConsecutiveBlankLines')]
    #[DataProvider('providerExtendedIndents')]
    public function test_format(array $actualLines, array $expectedLines): void
    {
        $formatted = $this->formatterFactory
            ->createFormatter()
            ->format(implode("\n", $actualLines));

        self::assertEquals($expectedLines, explode("\n", rtrim($formatted, "\n")));
    }

    public function test_preserves_reader_conditionals(): void
    {
        $source = "(ns a)\n(def x #?(:phel 1 :clj 2))\n(def y [#?@(:phel [1 2]) 3])\n(def z [#?(:clj 9)])\n(def t #?(:phel #unknown 1 :clj #unknown 2))\n";
        $formatter = $this->formatterFactory->createFormatter();
        self::assertSame($source, $formatter->format($source));
        self::assertSame($source, $formatter->format($formatter->format($source)));
    }

    public function test_preserves_nested_reader_conditional_features(): void
    {
        $source = "(ns a)\n(def x #?(#?(:phel :phel) 1 :default 2))\n(def y [#?@(:default [3] #?(:phel #?(:phel :phel)) [1 2])])\n";
        $formatter = $this->formatterFactory->createFormatter();
        self::assertSame($source, $formatter->format($source));
        self::assertSame($source, $formatter->format($formatter->format($source)));
    }

    public static function providerIndent(): Generator
    {
        yield 'Indent list with two variables' => [
            [
                '(x a',
                'b',
                'c)',
            ],
            [
                '(x a',
                '   b',
                '   c)',
            ],
        ];

        yield 'Indent list with one variable' => [
            [
                '(x',
                'b',
                'c)',
            ],
            [
                '(x',
                ' b',
                ' c)',
            ],
        ];

        yield 'Indent if block' => [
            [
                '(if (= x 1)',
                'true',
                'false)',
            ],
            [
                '(if (= x 1)',
                '  true',
                '  false)',
            ],
        ];

        yield 'Indent do block' => [
            [
                '(do',
                '(foo)',
                '(bar))',
            ],
            [
                '(do',
                '  (foo)',
                '  (bar))',
            ],
        ];

        yield 'Indent do block 2' => [
            [
                '(do (foo)',
                '(bar))',
            ],
            [
                '(do (foo)',
                '    (bar))',
            ],
        ];

        yield 'Indent case block' => [
            [
                '(case (+ 7 5)',
                '3 :small',
                '12 :big)',
            ],
            [
                '(case (+ 7 5)',
                '  3  :small',
                '  12 :big)',
            ],
        ];

        yield 'Align cond pairs' => [
            [
                '(cond',
                'won? :won',
                '(board-full? b) :draw',
                ':else :playing)',
            ],
            [
                '(cond',
                '  won?            :won',
                '  (board-full? b) :draw',
                '  :else           :playing)',
            ],
        ];

        yield 'Align case pairs with default' => [
            [
                '(case x',
                '1 :one',
                '200 :two-hundred',
                ':other)',
            ],
            [
                '(case x',
                '  1   :one',
                '  200 :two-hundred',
                '  :other)',
            ],
        ];

        yield 'Align let bindings' => [
            [
                '(let [x 1',
                'longer 2',
                'a 3]',
                '(+ x longer a))',
            ],
            [
                '(let [x      1',
                '      longer 2',
                '      a      3]',
                '  (+ x longer a))',
            ],
        ];

        yield 'Single line cond not aligned' => [
            ['(cond a 1 b 2)'],
            ['(cond a 1 b 2)'],
        ];

        yield 'Cond with single pair not aligned' => [
            [
                '(cond',
                'a 1)',
            ],
            [
                '(cond',
                '  a 1)',
            ],
        ];

        yield 'Align condp pairs with default' => [
            [
                '(condp = x',
                '1 :one',
                '200 :two-hundred',
                ':other)',
            ],
            [
                '(condp = x',
                '  1   :one',
                '  200 :two-hundred',
                '  :other)',
            ],
        ];

        yield 'Align cond with long-form key' => [
            [
                '(cond',
                '(< x 10) :small',
                ':else :big)',
            ],
            [
                '(cond',
                '  (< x 10) :small',
                '  :else    :big)',
            ],
        ];

        yield 'Cond odd count not aligned' => [
            [
                '(cond',
                'a 1',
                'b)',
            ],
            [
                '(cond',
                '  a 1',
                '  b)',
            ],
        ];

        yield 'Align when-let bindings' => [
            [
                '(when-let [x 1',
                'longer 2]',
                '(+ x longer))',
            ],
            [
                '(when-let [x      1',
                '           longer 2]',
                '  (+ x longer))',
            ],
        ];

        yield 'Align if-let bindings' => [
            [
                '(if-let [x 1',
                'longer 2]',
                'true',
                'false)',
            ],
            [
                '(if-let [x      1',
                '         longer 2]',
                '  true',
                '  false)',
            ],
        ];

        yield 'Align loop bindings' => [
            [
                '(loop [i 0',
                'total 0]',
                '(recur (inc i) total))',
            ],
            [
                '(loop [i     0',
                '       total 0]',
                '  (recur (inc i) total))',
            ],
        ];

        yield 'For bindings not aligned as pairs' => [
            [
                '(for [x :in xs',
                'y :in ys]',
                'body)',
            ],
            [
                '(for [x :in xs',
                '      y :in ys]',
                '  body)',
            ],
        ];

        yield 'Map literal not aligned' => [
            [
                '{:a 1',
                ':bbbb 2}',
            ],
            [
                '{:a 1',
                ' :bbbb 2}',
            ],
        ];

        yield 'Plain vector not aligned' => [
            [
                '[a 1',
                'bb 22]',
            ],
            [
                '[a 1',
                ' bb 22]',
            ],
        ];

        yield 'Nested cond aligns independently' => [
            [
                '(cond',
                'a :outer-a',
                'bigger :outer-big)',
            ],
            [
                '(cond',
                '  a      :outer-a',
                '  bigger :outer-big)',
            ],
        ];

        yield 'Cond with multi-line key not aligned (regression #1986)' => [
            [
                '(cond',
                '  (some (fn [k] (contains? query k)) ks) :set-op',
                '  (and (contains? query :values)',
                '       (not (contains? query :select))) :values-only',
                '  :else :select)',
            ],
            [
                '(cond',
                '  (some (fn [k] (contains? query k)) ks) :set-op',
                '  (and (contains? query :values)',
                '       (not (contains? query :select))) :values-only',
                '  :else :select)',
            ],
        ];

        yield 'Case with multi-line key not aligned (regression #1986)' => [
            [
                '(case x',
                '  (foo',
                '   bar) :first',
                '  :baz :second',
                '  :default)',
            ],
            [
                '(case x',
                '  (foo',
                '   bar) :first',
                '  :baz :second',
                '  :default)',
            ],
        ];

        yield 'Indent def block' => [
            [
                '(def foo',
                '1)',
            ],
            [
                '(def foo',
                '  1)',
            ],
        ];

        yield 'Indent defn block' => [
            [
                '(defn foo [x]',
                '(+ x 1))',
            ],
            [
                '(defn foo [x]',
                '  (+ x 1))',
            ],
        ];

        yield 'Indent defn block 2' => [
            [
                '(defn foo',
                '[x]',
                '(+ x 1))',
            ],
            [
                '(defn foo',
                '  [x]',
                '  (+ x 1))',
            ],
        ];

        yield 'Indent defbench block' => [
            [
                '(defbench bench-sum',
                '{:revs 200}',
                '(reduce + 0 ints))',
            ],
            [
                '(defbench bench-sum',
                '  {:revs 200}',
                '  (reduce + 0 ints))',
            ],
        ];

        yield 'Indent let block' => [
            [
                '(let [x 1',
                'y 2]',
                '(+ x 1))',
            ],
            [
                '(let [x 1',
                '      y 2]',
                '  (+ x 1))',
            ],
        ];

        yield 'Indent map block' => [
            [
                '{:x 1',
                ':y 2}',
            ],
            [
                '{:x 1',
                ' :y 2}',
            ],
        ];

        yield 'Indent let nested block' => [
            [
                '(let [a {:x 1',
                ':y 2}]',
                '(:x a))',
            ],
            [
                '(let [a {:x 1',
                '         :y 2}]',
                '  (:x a))',
            ],
        ];

        yield 'Indent nested def block' => [
            [
                '(def foo',
                '(fn [bar]',
                '(inc bar)))',
            ],
            [
                '(def foo',
                '  (fn [bar]',
                '    (inc bar)))',
            ],
        ];
    }

    public static function providerReformatted(): Generator
    {
        yield 'One liner List' => [
            ['( 1 2 3 )'],
            ['(1 2 3)'],
        ];

        yield 'One liner Vector' => [
            ['[ 1 2 3 ]'],
            ['[1 2 3]'],
        ];

        yield 'One liner Map' => [
            ['{ :a 1 :b 2 }'],
            ['{:a 1 :b 2}'],
        ];

        yield 'Remove new lines without empty spaces' => [
            [
                '(',
                'foo',
                ')',
            ],
            ['(foo)'],
        ];

        yield 'Remove new lines with empty space in the beginning at the middle string' => [
            [
                '(',
                '  foo',
                ')',
            ],
            ['(foo)'],
        ];

        yield 'Remove new lines with empty space at the end of the first string' => [
            [
                '(foo ',
                ')',
            ],
            ['(foo)'],
        ];

        yield 'Remove new lines with empty space at the beginning of the second string' => [
            [
                '(foo',
                '  )',
            ],
            ['(foo)'],
        ];
    }

    public static function providerRemoveConsecutiveBlankLines(): Generator
    {
        yield 'Collapse multiple blank lines between top-level forms' => [
            [
                '(def a 1)',
                '',
                '',
                '',
                '(def b 2)',
            ],
            [
                '(def a 1)',
                '',
                '(def b 2)',
            ],
        ];

        yield 'Keep a single blank line between top-level forms' => [
            [
                '(def a 1)',
                '',
                '(def b 2)',
            ],
            [
                '(def a 1)',
                '',
                '(def b 2)',
            ],
        ];

        yield 'Collapse blank lines inside a body' => [
            [
                '(defn foo []',
                '  (println 1)',
                '',
                '',
                '  (println 2))',
            ],
            [
                '(defn foo []',
                '  (println 1)',
                '',
                '  (println 2))',
            ],
        ];

        yield 'Collapse blank lines after a comment' => [
            [
                ';; a comment',
                '',
                '',
                '',
                '(def a 1)',
            ],
            [
                ';; a comment',
                '',
                '(def a 1)',
            ],
        ];
    }

    public static function providerExtendedIndents(): Generator
    {
        yield 'doseq body is block-indented' => [
            [
                '(doseq [x coll]',
                '(println x))',
            ],
            [
                '(doseq [x coll]',
                '  (println x))',
            ],
        ];

        yield 'dotimes body is block-indented' => [
            [
                '(dotimes [i 3]',
                '(println i))',
            ],
            [
                '(dotimes [i 3]',
                '  (println i))',
            ],
        ];

        yield 'defprotocol methods are inner-indented' => [
            [
                '(defprotocol Speakable',
                '(speak [this]))',
            ],
            [
                '(defprotocol Speakable',
                '  (speak [this]))',
            ],
        ];

        yield 'reify body is inner-indented' => [
            [
                '(reify Speakable',
                '(speak [this] "hi"))',
            ],
            [
                '(reify Speakable',
                '  (speak [this] "hi"))',
            ],
        ];

        yield 'lazy-seq body is block-indented' => [
            [
                '(lazy-seq',
                '(cons 1 nil))',
            ],
            [
                '(lazy-seq',
                '  (cons 1 nil))',
            ],
        ];

        yield 'with-output-buffer body is block-indented' => [
            [
                '(with-output-buffer',
                '(print 1))',
            ],
            [
                '(with-output-buffer',
                '  (print 1))',
            ],
        ];

        yield 'defstruct body is inner-indented' => [
            [
                '(defstruct point',
                '[x y])',
            ],
            [
                '(defstruct point',
                '  [x y])',
            ],
        ];
    }

    public function test_format_appends_trailing_newline_when_missing(): void
    {
        $formatted = $this->formatterFactory
            ->createFormatter()
            ->format("(ns demo)\n(defn foo []\n  (println 1))");

        self::assertStringEndsWith("\n", $formatted);
    }

    public function test_format_does_not_double_trailing_newline_when_already_present(): void
    {
        $source = "(ns demo)\n(defn foo []\n  (println 1))\n";
        $formatted = $this->formatterFactory
            ->createFormatter()
            ->format($source);

        self::assertStringEndsWith("\n", $formatted);
        self::assertStringEndsNotWith("\n\n", $formatted);
    }

    /**
     * A generated data file: one literal with thousands of elements over many
     * lines. Formatting it must be a walk, not a quadratic re-copy of the
     * sibling list at every step (#3218: 486 KB of sprite data took 95 s).
     * The bound is loose on purpose; the quadratic version took seconds
     * for this input, the linear one takes tens of milliseconds.
     */
    public function test_a_wide_generated_literal_formats_in_linear_time(): void
    {
        $numbers = array_map(static fn(int $i): int => $i % 256, range(0, 3999));
        $lines = [];
        foreach (array_chunk($numbers, 16) as $chunk) {
            $lines[] = '   ' . implode(' ', $chunk);
        }

        $source = "(ns probe.table)\n\n(def data\n  [" . ltrim(implode("\n", $lines)) . "])\n";
        $formatter = $this->formatterFactory->createFormatter();

        $started = hrtime(true);
        $formatted = $formatter->format($source);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertSame($source, $formatted, 'an already formatted table is left alone');
        self::assertLessThan(2.0, $seconds, sprintf('formatting 4000 elements over 250 lines took %.2fs', $seconds));
    }

    public static function providerRemoveTrailingWhitespaceRule(): Generator
    {
        yield 'Remove basic trailing whitespace' => [
            ['  '],
            [''],
        ];

        yield 'Remove trailing whitespace after list' => [
            ['(foo bar) '],
            ['(foo bar)'],
        ];

        yield 'Remove trailing whitespace between list' => [
            [
                '(foo bar) ',
                '(foo bar)',
            ],
            [
                '(foo bar)',
                '(foo bar)',
            ],
        ];

        yield 'Remove trailing whitespace inside list' => [
            [
                '(a',
                ' ',
                ' x)',
            ],
            [
                '(a',
                '',
                ' x)',
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Gacela\Framework\Attribute\CacheableConfig;
use Gacela\Framework\Gacela;
use Phel\Api\Application\FormReader;
use Phel\Api\Application\LocalNames;
use Phel\Api\Application\NameReader;
use Phel\Api\Application\SourcePoint;
use Phel\Compiler\CompilerFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_replace;
use function strpos;

final class LocalNamesTest extends TestCase
{
    protected function setUp(): void
    {
        CacheableConfig::reset();
        Gacela::bootstrap(__DIR__);
    }

    protected function tearDown(): void
    {
        CacheableConfig::reset();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideSources')]
    public function test_it_lists_the_names_at_the_caret(string $marked, array $expected): void
    {
        $col = (int) strpos($marked, '|') + 1;
        $source = str_replace('|', '', $marked);
        $form = new FormReader(new CompilerFacade())->at($source, 'a.phel', 1, $col);
        $word = new NameReader(new CompilerFacade())->at($source, 1, $col)->name;

        self::assertSame($expected, LocalNames::at($form, new SourcePoint(1, $col), $word));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideSources(): iterable
    {
        yield 'parameters' => ['(defn f [abc & more] (g |))', ['abc', 'more']];
        yield 'one arity' => ['(defn f ([a] a) ([b c] (g |)))', ['b', 'c']];
        yield 'after the function' => ['(do (defn f [a] a) |)', []];
        yield 'body of let' => ['(let [a 1 b 2] |)', ['a', 'b']];
        yield 'value in let' => ['(let [a 1 b (f |) c 3] a)', ['a']];
        yield 'a symbol as the value' => ['(let [abc 1 x ab|] x)', ['abc']];
        yield 'a missing value' => ['(let [a 1 b |] a)', ['a']];
        yield 'the name itself' => ['(let [a 1 b| 2] a)', ['a']];
        yield 'nested' => ['(defn f [a] (let [b a] (fn [c] (|))))', ['a', 'b', 'c']];
        yield 'then' => ['(if-let [a 1] (f |) 2)', ['a']];
        yield 'then, not written yet' => ['(if-let [a 1] |)', ['a']];
        yield 'else' => ['(if-let [a 1] 2 (f |))', []];
        yield 'clause of match' => ['(match [x] [a] 1 [b] (f |) [c] 3)', ['b']];
        yield 'clause of match, not written yet' => ['(match [x] [a] 1 [b] |)', ['b']];
        yield 'else, not written yet' => ['(if-let [a 1] (f 2) |)', ['a']];
        yield 'doseq' => ['(doseq [a xs [b c] ys :let [d 1]] (f |))', ['a', 'b', 'c', 'd']];
        yield 'collection of for' => ['(for [a xs b (f |)] b)', ['a']];
        yield 'dotimes' => ['(dotimes [i 3] (f |))', ['i']];
        yield 'letfn, also a function behind the caret' => ['(letfn [(f [a] (g |)) (g [b] b)] 1)', ['f', 'a', 'g']];
        yield 'between two pairs' => ['(let [a 1 | b 2] a)', ['a']];
        yield 'catch' => ['(try 1 (catch \Exception e (f |)))', ['e']];
        yield 'method of a record' => ['(defrecord R [a] P (f [this b] (|)))', ['a', 'this', 'b']];
        yield 'map pattern' => ['(let [{:keys [a] b :b :as c} m] (|))', ['c', 'a', 'b']];
        yield 'default in a pattern' => ['(defn f [zeta {:keys [a b] :or {b (g |)}}] a)', ['zeta', 'a']];
        yield 'function in a default' => ['(let [{:keys [a] :or {a (fn [k] |)}} {}] a)', ['k']];
        yield 'behind a value with metadata' => ['(let [a ^:foo [1] b 2] |)', ['a', 'b']];
        yield 'behind a call with metadata' => ['(defn f [a] (h ^:foo (g a) (let [b 1] |)))', ['a', 'b']];
        yield 'in a form with metadata' => ['(defn f [a] ^:foo (let [b 1] |))', ['a', 'b']];
        yield 'in a splicing unquote' => ['(defmacro f [a] `(foo ~@(map (fn [b] |) a)))', ['a', 'b']];
        yield 'in an unquote' => ['(defmacro m [a] `(do ~(let [b 1] |) 1))', ['a', 'b']];
        yield 'in a map and a set' => ['(let [a 1] {:k #{(f |)}})', ['a']];
        yield 'a bracket is missing' => ['(def x 1) (defn f [a] (let [b 1] (g |) (defn h [c] c)', ['a', 'b']];
        yield 'nothing is closed' => ['(defn f [a] (let [b {:k (g |', ['a']];
        yield 'nothing is closed, in a word' => ['(let [abc 1 d 2] (f ab|', ['abc', 'd']];
        yield 'nothing is closed, in a set' => ['(let [a 1] #{a a |', ['a']];
        yield 'nothing is closed, in a short function' => ['(let [a 1] #(f % |', ['a']];
        yield 'names of definitions' => ['(binding [*a* 1] (f |))', []];
    }
}

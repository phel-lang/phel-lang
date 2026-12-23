<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Gacela\Framework\Attribute\CacheableConfig;
use Gacela\Framework\Gacela;
use Phel\Api\Application\LocalScopes;
use Phel\Compiler\CompilerFacade;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_search;
use function array_unique;
use function preg_replace;
use function substr;

final class LocalScopesTest extends TestCase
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
     * `x.1` marks a local that the first binding of the line makes, `x` alone is no local.
     */
    #[DataProvider('markedSources')]
    public function test_it_tells_locals_from_other_names(string $marked): void
    {
        $source = (string) preg_replace('/\.\d+/', '', $marked);

        self::assertSame($marked, $this->mark($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function markedSources(): iterable
    {
        yield 'let' => ['(let [x.1 1 y.2 x.1] (f x.1 y.2 z))'];
        yield 'let, a name twice' => ['(let [x.1 1 x.2 (inc x.1)] x.2)'];
        yield 'let, own value' => ['(let [x.1 x] x.1)'];
        yield 'let, ends with its form' => ['(do (let [x.1 1] x.1) x)'];
        yield 'loop' => ['(loop [x.1 1] (recur (inc x.1)))'];
        yield 'defn' => ['(defn f [x.1] (g x.1 y))'];
        yield 'defn with docstring and map' => ['(defn f "x" {:example "x" :inline (fn [x.1] x.1)} [x.2] x.2)'];
        yield 'defn with arities' => ['(defn f ([x.1] (f x.1 1)) ([x.2 y.3] (g x.2 y.3)) ([x.4 & more.5] [x.4 more.5]))'];
        yield 'defn with conditions' => ['(defn f [x.1] {:pre [(pos? x.1)]} x.1)'];
        yield 'defmacro' => ['(defmacro m [x.1 & body.2] (list x.1 body.2))'];
        yield 'fn' => ['(map (fn [x.1] (f x.1)) x)'];
        yield 'fn with a name' => ['(fn me.1 [x.2] (me.1 x.2))'];
        yield 'fn with arities' => ['(fn ([x.1] x.1) ([x.2 y.3] y.3))'];
        yield 'letfn' => ['(letfn [(f.1 [x.2] (g.3 x.2)) (g.3 [x.4] (f.1 x.4))] (f.1 x))'];
        yield 'if-let' => ['(if-let [x.1 (f x)] x.1 x)'];
        yield 'if-some' => ['(if-some [x.1 x] x.1 x)'];
        yield 'when-let' => ['(when-let [x.1 x] x.1 x.1)'];
        yield 'when-some' => ['(when-some [x.1 x] x.1)'];
        yield 'when-first' => ['(when-first [x.1 x] x.1)'];
        yield 'for with pairs' => ['(for [x.1 xs y.2 x.1 :let [z.3 y.2] :when z.3 :while x.1] [x.1 y.2 z.3])'];
        yield 'for with verbs' => ['(for [x.1 :in x y.2 :range [0 x.1]] [x.1 y.2])'];
        yield 'for with reduce' => ['(for [x.1 xs :reduce [acc.2 x]] (+ acc.2 x.1))'];
        yield 'doseq' => ['(doseq [[k.1 v.2] m] (f k.1 v.2 m))'];
        yield 'dofor' => ['(dofor [x.1 :in xs] x.1)'];
        yield 'dotimes' => ['(dotimes [i.1 i] i.1)'];
        yield 'foreach' => ['(foreach [k.1 v.2 v] (f k.1 v.2))'];
        yield 'as->' => ['(as-> x x.1 (f x.1))'];
        yield 'catch' => ['(try x (catch \Exception e.1 (f e.1)) (finally e))'];
        yield 'with-open' => ['(with-open [f.1 (open f)] f.1)'];
        yield 'defmethod' => ['(defmethod area :square [{:side s.1}] (* s.1 s.1))'];
        yield 'defmethod with arities' => ['(defmethod m :a ([x.1] x.1) ([x.2 y.3] [x.2 y.3]))'];
        yield 'reify' => ['(reify P (f [this.1 x.2] (g this.1 x.2)) Q (h [this.3] x))'];
        yield 'extend-type' => ['(extend-type :string P (f [s.1] s.1) (g ([a.2] a.2) ([a.3 b.4] b.4)))'];
        yield 'extend-protocol' => ['(extend-protocol P :string (f [s.1] s.1) nil (f [n.2] n.2))'];
        yield 'defrecord' => ['(defrecord R [a.1 b.2] P (f [this.3 a.4] (+ a.4 b.2)))'];
        yield 'defprotocol' => ['(let [x.1 1] (defprotocol P (f [this.2 x.3] "x") (g [this.4] [this.5 y.6])) x.1)'];
        yield 'defenum' => ['(defenum E :a "a" :php (label [this.1 x.2] x.2))'];
        yield 'deftrace' => ['(deftrace f [x.1] x.1)'];
        yield 'are' => ['(are [x.1 y.2] (= x.1 y.2) x 1 y 2)'];
        yield 'match' => ['(match [x y] [a.1 [b.2 & c.3]] (f a.1 b.2 c.3) [{:k d.4} _] d.4 :else a)'];
        yield 'a function called match' => ['[(match 1 x) (match 1 x x) (re/match a x) (re/match [a b] [x])]'];
        yield 'match with guard and name' => ['(match [x] [(a.1 :guard f)] a.1 [([b.2 _] :as c.3)] [b.2 c.3] [(:or 1 2)] x)'];
        yield 'binding names a definition' => ['(let [x.1 1] (binding [x x.1] x.1))'];
        yield 'with-redefs names a definition' => ['(let [x.1 1] (with-redefs [x x.1] (f)))'];
        yield 'as-> in ->' => ['(-> x (f y) (as-> x.1 {:sum x.1}))'];
        yield 'as-> in some-> and doto' => ['[(some-> 5 (as-> x.1 [x.1 y])) (doto y (as-> y.2 y.2))]'];
        yield 'as-> in cond->' => ['(cond-> x (as-> y y.1 y.1) (as-> x.2 (inc x.2)))'];
        yield 'def names a definition' => ['(let [x.1 1] (def x x.1) (defonce x 1) (declare x))'];
        yield 'var names a definition' => ["(defn f [x.1] [x.1 (deref #'x) (var x)])"];
        yield 'a macro behind an alias' => ['[(t/are [x.1] (= x.1 y) 1) (phel.core/when-let [x.2 1] x.2)]'];
        yield 'quoted' => ["(let [x.1 1] 'x '[x] x.1)"];
        yield 'in every collection' => ['(let [x.1 1] [x.1 {x.1 x.1} #{x.1} (x.1 x.1)])'];
        yield 'another let' => ['(my/let [x 1] x)'];
        yield 'a qualified name' => ['(let [x.1 1] my/x)'];
        yield 'nothing to bind' => ['(let) (fn) (for) (if-let) (letfn) (catch) (defrecord R) (foreach []) (let x x) (match)'];
        yield 'vector pattern' => ['(let [[a.1 [b.2] & c.3 :as d.4] x] [a.1 b.2 c.3 d.4])'];
        yield 'map pattern, keys' => ['(let [{:keys [a.1 x/b.2] :strs [c.3] :syms [d.4] :as e.5} x] [a.1 b.2 c.3 d.4 e.5])'];
        yield 'map pattern, both orders' => ['(let [{a.1 :a [b.2] :b :c c.3 :d {:keys [d.4]}} x] [a.1 b.2 c.3 d.4])'];
        yield 'map pattern, a name as the key' => ['(fn [x.1 {x.1 y.2}] y.2)'];
        yield 'map pattern, defaults' => ['(fn [{:keys [a.1] :or {a.1 (f a)}}] a.1)'];
        yield 'a default sees the names before it' => ['(let [{:keys [x.1 y.2 z.3] :or {y.2 (/ x.1 z)}} m] y.2)'];
        yield 'a default sees the whole map' => ['(let [{:keys [y.1] :as x.2 :or {y.1 x.2}} m] y.1)'];
        yield 'a default sees what the vector bound' => ['(fn [[x.1 {:keys [y.2] :or {y.2 x.1}}]] y.2)'];
        yield 'a default sees every plain parameter' => ['(fn [{:keys [y.1] :or {y.1 x.2}} x.2] y.1)'];
        yield 'nested scopes' => ['(defn f [x.1] (let [y.2 x.1] (fn [x.3] (g x.3 y.2))) x.1)'];
    }

    private function mark(string $source): string
    {
        $scopes = LocalScopes::of(new CompilerFacade()->readFormsBestEffort($source));
        $places = [];
        foreach ($scopes->symbols() as $symbol) {
            $binding = $scopes->bindingOf($symbol);
            self::assertInstanceOf(Symbol::class, $binding);
            $places[$this->endOf($symbol)] = $this->endOf($binding);
        }

        $bindings = array_unique($places);
        sort($bindings);
        krsort($places);
        foreach ($places as $end => $binding) {
            $source = substr($source, 0, $end) . '.' . ((int) array_search($binding, $bindings, true) + 1) . substr($source, $end);
        }

        return $source;
    }

    private function endOf(Symbol $symbol): int
    {
        $end = $symbol->getEndLocation();
        self::assertInstanceOf(SourceLocation::class, $end);

        return $end->getColumn();
    }
}

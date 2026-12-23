<?php

declare(strict_types=1);

namespace PhelTest\Integration\Lsp;

use Phel;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lsp\Application\Rpc\RequestDispatcher;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Domain\NotificationSink;
use Phel\Lsp\LspFactory;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_reverse;
use function count;
use function explode;
use function file_put_contents;
use function implode;
use function mb_substr;
use function mkdir;
use function preg_replace;
use function realpath;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function uniqid;
use function usort;

/**
 * Each file marks what a rename changes: `{Point|Dot}`. The caret is at `{^`.
 */
final class RenamePlacesTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    private Session $session;

    private RequestDispatcher $dispatcher;

    /** @var array<string, mixed> */
    private array $caret = [];

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Phel::clear();
        GlobalEnvironmentSingleton::initializeNew();

        $dir = sys_get_temp_dir() . '/' . uniqid('phel-lsp-places-', true);
        mkdir($dir, 0o777, true);
        $this->dir = (string) realpath($dir);
        $factory = new LspFactory();
        $this->dispatcher = $factory->createDispatcher();
        $this->session = new Session($factory->createDocumentStore(), new class() implements NotificationSink {
            public function notify(string $method, array $params): void {}
        });
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    /**
     * @param array<string, string> $marked by file
     */
    #[DataProvider('provideProjects')]
    public function test_a_rename_changes_each_place(string $newName, array $marked): void
    {
        $changes = $this->rename($marked, $newName)['result']['changes'];

        $actual = [];
        foreach ($marked as $file => $text) {
            $actual[$file] = $this->apply($this->before($text), $changes[$this->uri($file)] ?? []);
        }

        self::assertSame(array_map(static fn(string $it): string => (string) preg_replace('/\\{\\^?[^|{}]+\\|([^|{}]+)\\}/', '$1', $it), $marked), $actual);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function provideProjects(): iterable
    {
        yield 'a record as a PHP class' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n(defn f [^{Point|Dot} p ^?{Point|Dot} q ^string s] ({Point|Dot}. 1))\n"
                . "(defn ^{Point|Dot} g [^{:tag [{Point|Dot} Countable]} p] ({->Point|->Dot} 1))\n(let [Point 1] Point)\n",
            'b' => "(ns p.b (:require p.a :as a :refer [{Point|Dot}]))\n[(a/{Point|Dot}. 1) (new a/{Point|Dot} 1) (instance? {Point|Dot} x) (a/{Point?|Dot?} x) (q/Point. 1) :Point]\n",
        ]];
        yield 'a record behind :use' => ['Dot', [
            'a' => "(ns my-app.shapes)\n(defrecord {^Point|Dot} [x])\n",
            'b' => "(ns p.b (:use my_app.shapes.{Point|Dot} DateTime))\n(defn f [^{Point|Dot} p ^DateTime d] ({Point|Dot}. 1))\n",
            'c' => "(ns p.c)\n(defrecord Point [x])\n(Point. 1)\n",
        ]];
        yield 'a class behind an alias, and with a dash' => ['large-box', [
            'a' => "(ns my-app.shapes)\n(defstruct {^big-box|large-box} [x])\n({big-box|large-box}. 1)\n",
            'b' => "(ns p.b (:use my_app.shapes.{big_box|large_box} :as Box))\n(defn f [^Box b big-box] (Box. 1))\n",
            'c' => "(ns p.c (:require my-app.shapes))\n(use my_app.shapes.{big_box|large_box})\n({big_box|large_box}. 1)\n(defn g [^my_app.shapes.{big_box|large_box} b] b)\n",
        ]];
        yield 'a type in a string' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n(def ä [\"Point\"\n  (fn [ü ^\"?{Point|Dot}\" p ^{:tag \"int|{Point|Dot}\"} q ^\"\\\\Point\" r ^string s] \"^Point\")])\n",
            'b' => "(ns p.b (:use p.a.{Point|Dot}))\n(defn f [^\"{Point|Dot}|null\" p ^\"\\\\p\\\\a\\\\{Point|Dot}\" q ^\"?Points\" r] p)\n",
        ]];
        yield 'an interface behind :use' => ['title', [
            'a' => "(ns p.a)\n(definterface Named ({^label|title} [this]))\n",
            'b' => "(ns p.b (:require p.a :as a) (:use p.a.Named))\n(defenum Suit :hearts Named ({label|title} [this] 7))\n(a/{label|title} Suit/hearts)\n",
        ]];
        yield 'the caret in a constructor' => ['Dot', ['a' => "(ns p.a)\n(defstruct {Point|Dot} [x])\n({^Point|Dot}. 1)\n"]];
        yield 'an enum' => ['Color', [
            'a' => "(ns p.a)\n(defenum {^Suit|Color} :hearts)\n[{Suit|Color}/hearts (.-value {Suit|Color}/hearts) ({Suit?|Color?} 1) (Suitable/hearts 1)]\n",
            'b' => "(ns p.b (:require p.a :refer [{Suit|Color}]))\n{Suit|Color}/hearts\n",
        ]];
        yield 'the caret in a case of an enum' => ['Color', ['a' => "(ns p.a)\n(defenum {Suit|Color} :hearts)\n{^Suit|Color}/hearts\n"]];
        yield 'an exception' => ['Oops', [
            'a' => "(ns p.a)\n(defexception {^Broken|Oops})\n(try (throw ({Broken|Oops}. \"m\")) (catch {Broken|Oops} e ({Broken?|Oops?} e)))\n",
        ]];
        yield 'an alias is no type' => ['Dot', [
            'a' => "(ns p.a (:require p.b :as Point))\n(defstruct {^Point|Dot} [x])\n(Point/f 1)\n",
            'b' => "(ns p.b)\n(defn f [x] x)\n",
        ]];
        yield 'a method of an interface' => ['title', [
            'a' => "(ns p.a)\n(definterface Named ({^label|title} [this]))\n({label|title} 1)\n",
            'b' => "(ns p.b (:require p.a :as a))\n(defenum Suit :hearts a/Named ({label|title} [this] 7))\n(defenum Color :red :php (label [this] 1))\n(defn label [] 1)\n",
        ]];
        yield 'the caret in an implementation beside an own function' => ['size', [
            'a' => "(ns p.a)\n(defprotocol Shape ({area|size} [this]))\n",
            'b' => "(ns p.b (:require p.a :as a))\n(defn area [] 1)\n(extend-type :string a/Shape ({^area|size} [s] (area)))\n",
        ]];
        yield 'an own function beside methods of PHP' => ['total', [
            'a' => "(ns p.a (:use Countable))\n(defn {^count|total} [x] 1)\n(defrecord A [x] Countable (count [this] ({count|total} x)))\n"
                . "(defstruct b [x] \\Countable (count [this] 1))\n(reify JsonSerializable (jsonSerialize [this] 1) Countable (count [this] 1))\n",
        ]];
        yield 'a protocol that a part of a namespace gets by :refer' => ['size', [
            'a' => "(ns p.a)\n(defprotocol Shape ({^area|size} [this]))\n",
            'b' => "(ns p.b (:require p.a :refer [Shape]))\n(load \"c\")\n",
            'c' => "(in-ns p.b)\n(extend-type :string Shape ({area|size} [s] 1))\n",
        ]];
        yield 'code between quotes is no tag' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n(defn show [Point] (str \"^\" Point \"$\"))\n(def pattern #\"^\") (defn f [^\"?{Point|Dot}\" p] p)\n",
        ]];
        yield 'a namespace that is called like a struct' => ['box', [
            'a' => "(ns p.a)\n(defstruct {^b|box} [x])\n",
            'b' => "(ns p.a.b)\n(defn area [] 5)\n[(p.a.b/area) (area)]\n",
        ]];
        yield 'a tag for a value is no struct of that name' => ['level', [
            'a' => "(ns p.a)\n(defstruct {^map|level} [w h])\n(defn g [^{map|level} m] m)\n",
            'b' => "(ns p.b (:require p.a :refer [{map|level}]))\n(defn f [^map m] ({map|level} 1 2))\n",
        ]];
        yield 'a type by its full class name' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n",
            'b' => "(ns p.b (:require p.a))\n[(new \\p\\a\\{Point|Dot} 1) (instance? p.a.{Point|Dot} x) (\\p\\a\\{Point|Dot}. 1) (fn [^p.a.{Point|Dot} p] p)]\n(extend-type \\p\\a\\{Point|Dot} S (area [s] 1))\n",
        ]];
        yield 'an interface by its full class name' => ['Titled', [
            'a' => "(ns p.a)\n(definterface {^Named|Titled} (label [this]))\n",
            'b' => "(ns p.b (:require p.a))\n(defstruct point [x] \\p\\a\\{Named|Titled} (label [this] 7))\n(reify p.a.{Named|Titled} (label [this] 7))\n",
        ]];
        yield 'a part of a namespace has the imports of the ns form' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n",
            'b' => "(ns p.b (:require p.a) (:use p.a.{Point|Dot}))\n(load \"c\")\n",
            'c' => "(in-ns 'p.b)\n(:x ({Point|Dot}. 1))\n(defn f [^{Point|Dot} p] (instance? {Point|Dot} p))\n",
        ]];
        yield 'the caret in a part of a namespace' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {Point|Dot} [x])\n",
            'b' => "(ns p.b (:require p.a) (:use p.a.{Point|Dot}))\n(load \"c\")\n",
            'c' => "(in-ns 'p.b)\n(instance? {^Point|Dot} 1)\n",
        ]];
        yield 'a file without a namespace' => ['Dot', [
            'a' => "(defrecord {^Point|Dot} [x])\n(defn f [^{Point|Dot} p] (:x ({Point|Dot}. (:x p))))\n(f ({->Point|->Dot} 3))\n",
        ]];
        yield 'an alias with the name of the class' => ['Dot', [
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n",
            'b' => "(ns p.b (:require p.a) (:use p.a.{Point|Dot} :as {Point|Dot}))\n(:x ({Point|Dot}. 1))\n",
        ]];
        yield 'what a multimethod adds' => ['size', [
            'a' => "(ns p.a)\n(defmulti {^area|size} :kind)\n(defmethod {area|size} :square [_] 1)\n(count (deref {area-methods|size-methods}))\n",
        ]];
    }

    #[TestWith(['a b'])]
    #[TestWith(['1x'])]
    #[TestWith(['x/y'])]
    #[TestWith([':k'])]
    #[TestWith(['nil'])]
    #[TestWith(['('])]
    #[TestWith(['"s"'])]
    #[TestWith(['Dot.'])]
    #[TestWith(['.dot'])]
    #[TestWith(['if'])]
    public function test_a_text_that_is_no_name_is_refused(string $newName): void
    {
        $response = $this->rename(['a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n"], $newName);

        self::assertSame('Cannot rename Point: "' . $newName . '" cannot be the name of a definition.', $response['error']['message']);
    }

    #[TestWith(['Other', 'Cannot rename Point: p.a has a definition Other already.'])]
    #[TestWith(['Dot', 'Cannot rename ->Point: p.a has a definition ->Dot already.'])]
    public function test_a_name_that_is_taken_is_refused(string $newName, string $reason): void
    {
        $response = $this->rename(['a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n(def Other 1)\n(defn ->Dot [] 1)\n"], $newName);

        self::assertSame($reason, $response['error']['message']);
    }

    /**
     * @param array<string, string> $marked
     */
    #[DataProvider('provideNamesWithAnotherMeaning')]
    public function test_a_name_that_means_something_else_is_refused(string $newName, int $line, array $marked): void
    {
        $response = $this->rename($marked, $newName);

        self::assertMatchesRegularExpression('~^Cannot rename total: ' . $newName . ' means something else in .*/[ab]\.phel, line ' . $line . '\.$~', $response['error']['message']);
    }

    /**
     * @return iterable<string, array{string, int, array<string, string>}>
     */
    public static function provideNamesWithAnotherMeaning(): iterable
    {
        yield 'a parameter' => ['sum', 3, ['a' => "(ns p.a)\n(def {^total|sum} 1)\n(defn f [sum] (+ sum total))\n"]];
        yield 'a function of the library in use' => ['count', 3, ['a' => "(ns p.a)\n(def {^total|count} 1)\n(defn f [xs] (count xs))\n"]];
        yield 'a function of a file that refers the old name' => ['sum', 2, [
            'a' => "(ns p.a)\n(def {^total|sum} 1)\n",
            'b' => "(ns p.b (:require p.a :refer [total]))\n(def sum 2)\n[total sum]\n",
        ]];
    }

    public function test_a_method_that_php_calls_is_refused(): void
    {
        $response = $this->rename([
            'a' => "(ns p.a)\n(definterface Named ({^label|title} [this]))\n(defn show [^Named n] (.label n))\n",
        ], 'title');

        self::assertMatchesRegularExpression('~^Cannot rename label: .*/a\.phel, line 3 calls \.label, and nobody knows on which value\.$~', $response['error']['message']);
    }

    public function test_a_method_of_a_php_interface_stands_for_nothing_else(): void
    {
        $marked = ['a' => "(ns p.a)\n(defn label [] 1)\n(defstruct pt [x] :php ({^label|x} [this] 7) Countable (count [this] 1))\n"];

        self::assertNull($this->rename($marked, 'title')['result']);
        self::assertNull($this->request('textDocument/hover', $this->caret)['result']);
        self::assertNull($this->request('textDocument/definition', $this->caret)['result']);
        self::assertSame([], $this->request('textDocument/references', $this->caret)['result']);
    }

    public function test_a_type_in_a_broken_file_is_a_use(): void
    {
        $response = $this->rename([
            'a' => "(ns p.a)\n(defrecord {^Point|Dot} [x])\n",
            'b' => "(ns p.b (:require p.a :as a))\n(defn f [\n  (a/Point. 1))\n",
        ], 'Dot');

        self::assertStringEndsWith('/b.phel mentions it, and the form in line 2 cannot be read.', $response['error']['message']);
    }

    public function test_a_file_with_two_namespaces_is_refused(): void
    {
        $response = $this->rename([
            'a' => "(ns p.a)\n(def {^total|sum} 1)\n(ns p.b)\n(def total 2)\n(ns p.c (:require p.a :as a))\na/total\n",
        ], 'sum');

        self::assertStringEndsWith('/a.phel mentions it, and the form in line 3 cannot be read.', $response['error']['message']);
    }

    /**
     * @param array<string, string> $marked
     *
     * @return array<string, mixed>
     */
    private function rename(array $marked, string $newName): array
    {
        foreach ($marked as $file => $text) {
            file_put_contents($this->dir . '/' . $file . '.phel', $this->before($text));
            $offset = strpos($text, '{^');
            if ($offset !== false) {
                $lines = explode("\n", $this->before(substr($text, 0, $offset)));
                $this->caret = [
                    'textDocument' => ['uri' => $this->uri($file)],
                    'position' => ['line' => substr_count(substr($text, 0, $offset), "\n"), 'character' => strlen($lines[count($lines) - 1])],
                ];
            }
        }

        $this->request('initialize', ['rootUri' => 'file://' . $this->dir]);
        foreach ($marked as $file => $text) {
            $this->session->documents()->open($this->uri($file), 'phel', 1, $this->before($text));
        }

        return $this->request('textDocument/rename', ['newName' => $newName, ...$this->caret]);
    }

    private function before(string $marked): string
    {
        return (string) preg_replace('/\{\^?([^|{}]+)\|[^|{}]+\}/', '$1', $marked);
    }

    /**
     * @param list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}> $edits
     */
    private function apply(string $source, array $edits): string
    {
        usort($edits, static fn(array $a, array $b): int => $a['range']['start'] <=> $b['range']['start']);
        $lines = explode("\n", $source);
        foreach (array_reverse($edits) as ['range' => ['start' => $start, 'end' => $end], 'newText' => $text]) {
            $line = $lines[$start['line']];
            $lines[$start['line']] = mb_substr($line, 0, $start['character']) . $text . mb_substr($line, $end['character']);
        }

        return implode("\n", $lines);
    }

    private function uri(string $file): string
    {
        return 'file://' . $this->dir . '/' . $file . '.phel';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(string $method, array $params): array
    {
        return (array) $this->dispatcher->dispatch(['id' => 1, 'method' => $method, 'params' => $params], $this->session);
    }
}

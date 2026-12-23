<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Gacela\Framework\Attribute\CacheableConfig;
use Gacela\Framework\Gacela;
use Phel\Api\Application\DefinitionReader;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Api\Definition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function implode;
use function trim;

final class DefinitionReaderTest extends TestCase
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
     * @param list<string> $expected name, kind, column and parameters
     */
    #[DataProvider('provideForms')]
    public function test_it_reads_what_a_form_defines(string $source, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn(Definition $it): string => trim($it->name . ' ' . $it->kind . ' ' . $it->col . ' ' . implode(' ', $it->signature)),
            $this->read($source),
        ));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideForms(): iterable
    {
        yield 'def' => ['(def a 1)', ['a def 6']];
        yield 'defonce' => ['(defonce a 1)', ['a def 10']];
        yield 'defn' => ['(defn f "doc" [x y] x)', ['f defn 7 [x y]']];
        yield 'defn with several arities' => ['(defn f ([x] x) ([x & more] x))', ['f defn 7 [x] [x & more]']];
        yield 'defmacro' => ['(defmacro m [x] x)', ['m defmacro 11 [x]']];
        yield 'defmulti' => ['(defmulti area :kind)', ['area defn 11', 'area-methods def 11', 'area-prefers def 11']];
        yield 'defmethod defines nothing' => ['(defmethod area :square [_] 1)', []];
        yield 'deftest' => ['(deftest test-a (is true))', ['test-a defn 10']];
        yield 'defspec' => ['(gen/defspec adds 10 [n] true)', ['adds defn 14 [n]']];
        yield 'defbench' => ['(defbench sorting (sort [2 1]))', ['sorting defn 11']];
        yield 'defstruct' => ['(defstruct point [x y])', ['point defstruct 12 [x y]', 'point? defn 12 [x]']];
        yield 'defrecord' => [
            '(defrecord Point [x y] Shape (area [this] 1))',
            ['Point defstruct 12 [x y]', '->Point defn 12 [x y]', 'map->Point defn 12 [map]', 'Point? defn 12 [x]'],
        ];
        yield 'deftype' => ['(deftype Box [v])', ['Box defstruct 10 [v]', '->Box defn 10 [v]', 'Box? defn 10 [x]']];
        yield 'defprotocol' => [
            '(defprotocol Shape "doc" (area [this] [this unit] "doc") (name-of [this]))',
            ['Shape defprotocol 14', 'area defn 27 [this] [this unit]', 'name-of defn 59 [this]'],
        ];
        yield 'definterface' => ['(definterface Tag (tag-of [this]))', ['Tag definterface 15', 'tag-of defn 20 [this]']];
        yield 'defenum' => ['(defenum Suit :hearts "h")', ['Suit defenum 10', 'Suit? defn 10 [x]']];
        yield 'defexception' => ['(defexception Broken)', ['Broken defexception 15', 'Broken? defn 15 [x]']];
        yield 'inside of another form' => ['(let [n 1] (defn f [] n) (when true (def g 2)))', ['f defn 18 []', 'g def 42']];
        yield 'in a condition, a vector and a function' => ['(cond a (def b 1)) [(def c 1)] (defn f [] (def d 1))', ['b def 14', 'c def 26', 'f defn 38 []', 'd def 48']];
        yield 'in a comment, a quote and a macro' => ["(comment (def a 1)) '(def b 1) (defmacro m [] (quote (def c 1)))", ['m defmacro 42 []']];
        yield 'no name' => ['(def "a" 1) (defn) (def)', []];
    }

    public function test_it_reads_the_docstring_and_the_metadata(): void
    {
        [$private, $flagged, $old, $method, $plain] = $this->read(<<<'PHEL'
        (defn- secret "Counts." [x] x)
        (def ^:private hidden 1)
        (defn old "Adds." {:deprecated "use `new`"} [x] x)
        (defprotocol ^:deprecated Shape)
        (defn info "Mentions :deprecated and :private." [] 1)
        PHEL);

        self::assertSame(['Counts.', true], [$private->docstring, $private->private]);
        self::assertTrue($flagged->private);
        self::assertSame(['Adds.', 'use `new`', false], [$old->docstring, $old->deprecated, $old->private]);
        self::assertSame('deprecated', $method->deprecated);
        self::assertFalse($plain->isDeprecated() || $plain->private);
    }

    public function test_what_a_private_record_adds_is_public(): void
    {
        [$record, $constructor] = $this->read('(defrecord ^:private Point [x])');

        self::assertSame([true, false], [$record->private, $constructor->private]);
    }

    public function test_a_method_has_its_own_docstring(): void
    {
        $definitions = $this->read('(defprotocol Shape "A shape." (area [this] "The area.") (edges [this]))');

        self::assertSame(['A shape.', 'The area.', ''], array_map(static fn(Definition $it): string => $it->docstring, $definitions));
    }

    /**
     * @return list<Definition>
     */
    private function read(string $source): array
    {
        $definitions = [];
        foreach (new CompilerFacade()->readFormsBestEffort($source, 'main.phel') as $form) {
            $definitions = [...$definitions, ...new DefinitionReader()->definitionsIn($form, 'app.main', 'main.phel')];
        }

        return $definitions;
    }
}

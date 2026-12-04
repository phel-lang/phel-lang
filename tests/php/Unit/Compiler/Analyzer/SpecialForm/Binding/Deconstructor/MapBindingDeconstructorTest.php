<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm\Binding\Deconstructor;

use Phel;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\BindingValidatorInterface;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\Deconstructor;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\Deconstructor\MapBindingDeconstructor;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;
use PhelTest\Support\CapturesDeprecationsTrait;
use PhelTest\Unit\Compiler\Analyzer\SpecialForm\Binding\MapBindingForms;
use PhelTest\Unit\Compiler\Analyzer\SpecialForm\Binding\SequentialBindingForms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MapBindingDeconstructorTest extends TestCase
{
    use CapturesDeprecationsTrait;

    private MapBindingDeconstructor $deconstructor;

    protected function setUp(): void
    {
        Symbol::resetGen();

        $this->deconstructor = new MapBindingDeconstructor(
            new Deconstructor(
                $this->createStub(BindingValidatorInterface::class),
            ),
        );
    }

    protected function tearDown(): void
    {
        $this->stopCapturingDeprecations();
    }

    public function test_deconstruct_table(): void
    {
        // Test for binding like this (let [{:key a} x])
        // This will be destructured to this:
        // (let [__phel_1 (lookupSource x)
        //       __phel 2 (get __phel_1 :key)
        //       a __phel_2])

        $key = Keyword::create('key');
        $bindTo = Symbol::create('a');
        $value = Symbol::create('x');
        $binding = Phel::map($key, $bindTo);

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 (if (php/instanceof x PersistentMapInterface) x (Destructure/lookupSource x))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel 2 (get __phel_1 :key)
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    $key,
                ]),
            ],
            // a __phel_2
            [
                $bindTo,
                Symbol::createGenerated('__phel_2'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_table_nested_vector(): void
    {
        // Test for binding like this (let [{:key [a]} x])
        // This will be destructured to this:
        // (let [__phel_1 (lookupSource x)
        //       __phel 2 (get __phel_1 :key)
        //       __phel_3 __phel_2
        //       __phel_3 __phel_2
        //       __phel_4 (php/instanceof __phel_3 PersistentVectorInterface)
        //       __phel_5 (if (php/=== __phel_4 true) (php/aget __phel_3 0) (first __phel_3))
        //       __phel_6 (if (php/=== __phel_4 true) nil (next __phel_3))
        //       a __phel_5])

        $key = Keyword::create('key');
        $bindTo = Symbol::create('a');
        $value = Symbol::create('x');
        $binding = Phel::map($key, Phel::vector([$bindTo]));

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 (if (php/instanceof x PersistentMapInterface) x (Destructure/lookupSource x))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel 2 (get __phel_1 :key)
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    $key,
                ]),
            ],
            // __phel_3 __phel_2
            [
                Symbol::createGenerated('__phel_3'),
                Symbol::createGenerated('__phel_2'),
            ],
            // __phel_4 (php/instanceof __phel_3 PersistentVectorInterface)
            [
                SequentialBindingForms::synthetic('__phel_4'),
                SequentialBindingForms::isVector('__phel_3'),
            ],
            // __phel_5 (if (php/=== __phel_4 true) (php/aget __phel_3 0) (first __phel_3))
            [
                SequentialBindingForms::synthetic('__phel_5'),
                SequentialBindingForms::positional('__phel_4', '__phel_3', '__phel_3', 0),
            ],
            // __phel_6 (if (php/=== __phel_4 true) nil (next __phel_3))
            [
                SequentialBindingForms::synthetic('__phel_6'),
                SequentialBindingForms::step('__phel_4', '__phel_3', '__phel_3'),
            ],
            // a __phel_5
            [
                $bindTo,
                SequentialBindingForms::synthetic('__phel_5'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_keys(): void
    {
        // Test for binding like this (let [{:keys [a b]} x])
        // This will be destructured to this:
        // (let [__phel_1 (lookupSource x)
        //       __phel_2 (get __phel_1 :a)
        //       a __phel_2
        //       __phel_3 (get __phel_1 :b)
        //       b __phel_3])

        $binding = Phel::map(
            Keyword::create('keys'),
            Phel::vector([
                Symbol::create('a'),
                Symbol::create('b'),
            ]),
        );
        $value = Symbol::create('x');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 (if (php/instanceof x PersistentMapInterface) x (Destructure/lookupSource x))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel_2 (get __phel_1 :a)
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Keyword::create('a'),
                ]),
            ],
            // a __phel_2
            [
                Symbol::create('a'),
                Symbol::createGenerated('__phel_2'),
            ],
            // __phel_3 (get __phel_1 :b)
            [
                Symbol::createGenerated('__phel_3'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Keyword::create('b'),
                ]),
            ],
            // b __phel_3
            [
                Symbol::create('b'),
                Symbol::createGenerated('__phel_3'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_strs(): void
    {
        // Test for binding like this (let [{:strs [name age]} x])
        // This will be destructured to this:
        // (let [__phel_1 (lookupSource x)
        //       __phel_2 (get __phel_1 "name")
        //       name __phel_2
        //       __phel_3 (get __phel_1 "age")
        //       age __phel_3])

        $binding = Phel::map(
            Keyword::create('strs'),
            Phel::vector([
                Symbol::create('name'),
                Symbol::create('age'),
            ]),
        );
        $value = Symbol::create('x');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 (if (php/instanceof x PersistentMapInterface) x (Destructure/lookupSource x))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel_2 (get __phel_1 "name")
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    'name',
                ]),
            ],
            // name __phel_2
            [
                Symbol::create('name'),
                Symbol::createGenerated('__phel_2'),
            ],
            // __phel_3 (get __phel_1 "age")
            [
                Symbol::createGenerated('__phel_3'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    'age',
                ]),
            ],
            // age __phel_3
            [
                Symbol::create('age'),
                Symbol::createGenerated('__phel_3'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_syms(): void
    {
        // Test for binding like this (let [{:syms [a b]} x])
        // This will be destructured to this:
        // (let [__phel_1 (lookupSource x)
        //       __phel_2 (php/aget __phel_1 (quote a))
        //       a __phel_2
        //       __phel_3 (php/aget __phel_1 (quote b))
        //       b __phel_3])

        $binding = Phel::map(
            Keyword::create('syms'),
            Phel::vector([
                Symbol::create('a'),
                Symbol::create('b'),
            ]),
        );
        $value = Symbol::create('x');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 (if (php/instanceof x PersistentMapInterface) x (Destructure/lookupSource x))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel_2 (php/aget __phel_1 (quote a))
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Phel::list([
                        Symbol::create(Symbol::NAME_QUOTE),
                        Symbol::create('a'),
                    ]),
                ]),
            ],
            // a __phel_2
            [
                Symbol::create('a'),
                Symbol::createGenerated('__phel_2'),
            ],
            // __phel_3 (php/aget __phel_1 (quote b))
            [
                Symbol::createGenerated('__phel_3'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Phel::list([
                        Symbol::create(Symbol::NAME_QUOTE),
                        Symbol::create('b'),
                    ]),
                ]),
            ],
            // b __phel_3
            [
                Symbol::create('b'),
                Symbol::createGenerated('__phel_3'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_strs_with_as(): void
    {
        // Test for binding like this (let [{:strs [name] :as m} x])
        // This will be destructured to this:
        // (let [m (kwargs x)
        //       __phel_1 (lookupSource m)
        //       __phel_2 (get __phel_1 "name")
        //       name __phel_2])

        $binding = Phel::map(
            Keyword::create('strs'),
            Phel::vector([
                Symbol::create('name'),
            ]),
            Keyword::create('as'),
            Symbol::create('m'),
        );
        $value = Symbol::create('x');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // m (if (php/instanceof x PersistentMapInterface) x (Destructure/kwargs x))
            [
                Symbol::create('m'),
                MapBindingForms::kwargs($value),
            ],
            // __phel_1 (if (php/instanceof m PersistentMapInterface) m (Destructure/lookupSource m))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource(Symbol::create('m')),
            ],
            // __phel_2 (get __phel_1 "name")
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    'name',
                ]),
            ],
            // name __phel_2
            [
                Symbol::create('name'),
                Symbol::createGenerated('__phel_2'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_keys_with_as(): void
    {
        // Test for binding like this (let [{:keys [a] :as m} x])
        // This will be destructured to this:
        // (let [m (kwargs x)
        //       __phel_1 (lookupSource m)
        //       __phel_2 (get __phel_1 :a)
        //       a __phel_2])

        $binding = Phel::map(
            Keyword::create('keys'),
            Phel::vector([
                Symbol::create('a'),
            ]),
            Keyword::create('as'),
            Symbol::create('m'),
        );
        $value = Symbol::create('x');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // m (if (php/instanceof x PersistentMapInterface) x (Destructure/kwargs x))
            [
                Symbol::create('m'),
                MapBindingForms::kwargs($value),
            ],
            // __phel_1 (if (php/instanceof m PersistentMapInterface) m (Destructure/lookupSource m))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource(Symbol::create('m')),
            ],
            // __phel_2 (get __phel_1 :a)
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Keyword::create('a'),
                ]),
            ],
            // a __phel_2
            [
                Symbol::create('a'),
                Symbol::createGenerated('__phel_2'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_keys_with_or(): void
    {
        // Test for binding like this (let [{:keys [a b] :or {b 42}} x])
        // This will be destructured to this:
        // (let [__phel_1 (lookupSource x)
        //       __phel_2 (php/aget __phel_1 :a)
        //       a __phel_2
        //       __phel_3 (if (contains? __phel_1 :b) (php/aget __phel_1 :b) 42)
        //       b __phel_3])

        $binding = Phel::map(
            Keyword::create('keys'),
            Phel::vector([
                Symbol::create('a'),
                Symbol::create('b'),
            ]),
            Keyword::create('or'),
            Phel::map(
                Symbol::create('b'),
                42,
            ),
        );
        $value = Symbol::create('x');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 (if (php/instanceof x PersistentMapInterface) x (Destructure/lookupSource x))
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel_2 (php/aget __phel_1 :a)
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Keyword::create('a'),
                ]),
            ],
            // a __phel_2
            [
                Symbol::create('a'),
                Symbol::createGenerated('__phel_2'),
            ],
            // __phel_3 (if (contains? __phel_1 :b) (php/aget __phel_1 :b) 42)
            [
                Symbol::createGenerated('__phel_3'),
                Phel::list([
                    Symbol::create(Symbol::NAME_IF),
                    Phel::list([
                        Symbol::createForNamespace('phel.core', 'contains?'),
                        Symbol::createGenerated('__phel_1'),
                        Keyword::create('b'),
                    ]),
                    Phel::list([
                        Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                        Symbol::createGenerated('__phel_1'),
                        Keyword::create('b'),
                    ]),
                    42,
                ]),
            ],
            // b __phel_3
            [
                Symbol::create('b'),
                Symbol::createGenerated('__phel_3'),
            ],
        ], $bindings);
    }

    public function test_deconstruct_explicit_keys_with_or(): void
    {
        // Test for binding like this (let [{:a x :or {x 99}} val])
        // Explicit key binding with :or default

        $binding = Phel::map(
            Keyword::create('a'),
            Symbol::create('x'),
            Keyword::create('or'),
            Phel::map(
                Symbol::create('x'),
                99,
            ),
        );
        $value = Symbol::create('val');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            // __phel_1 val
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            // __phel_2 (if (contains? __phel_1 :a) (php/aget __phel_1 :a) 99)
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_IF),
                    Phel::list([
                        Symbol::createForNamespace('phel.core', 'contains?'),
                        Symbol::createGenerated('__phel_1'),
                        Keyword::create('a'),
                    ]),
                    Phel::list([
                        Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                        Symbol::createGenerated('__phel_1'),
                        Keyword::create('a'),
                    ]),
                    99,
                ]),
            ],
            // x __phel_2
            [
                Symbol::create('x'),
                Symbol::createGenerated('__phel_2'),
            ],
        ], $bindings);
    }

    public function test_or_default_form_is_bound_before_the_lookup(): void
    {
        // (let [{:a x :or {x (f)}} val]): the default runs even when :a is present (#4008)
        $defaultForm = Phel::list([Symbol::create('f')]);
        $binding = Phel::map(
            Keyword::create('a'),
            Symbol::create('x'),
            Keyword::create('or'),
            Phel::map(Symbol::create('x'), $defaultForm),
        );
        $value = Symbol::create('val');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, $value);

        self::assertEquals([
            [
                Symbol::createGenerated('__phel_1'),
                MapBindingForms::lookupSource($value),
            ],
            [
                Symbol::createGenerated('__phel_3'),
                $defaultForm,
            ],
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_IF),
                    Phel::list([
                        Symbol::createForNamespace('phel.core', 'contains?'),
                        Symbol::createGenerated('__phel_1'),
                        Keyword::create('a'),
                    ]),
                    Phel::list([
                        Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                        Symbol::createGenerated('__phel_1'),
                        Keyword::create('a'),
                    ]),
                    Symbol::createGenerated('__phel_3'),
                ]),
            ],
            [
                Symbol::create('x'),
                Symbol::createGenerated('__phel_2'),
            ],
        ], $bindings);
    }

    public function test_binding_first_pair_reads_the_keyword_as_the_lookup_key(): void
    {
        // Clojure order: (let [{tops :tops} x]) binds `tops` from key :tops,
        // which used to be rejected outright (#3115).
        $binding = Phel::map(
            Symbol::create('tops'),
            Keyword::create('tops'),
        );

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));

        self::assertEquals([
            [Symbol::createGenerated('__phel_1'), MapBindingForms::lookupSource(Symbol::create('x'))],
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    Keyword::create('tops'),
                ]),
            ],
            [Symbol::create('tops'), Symbol::createGenerated('__phel_2')],
        ], $bindings);
    }

    public function test_binding_first_pair_reads_a_string_as_the_lookup_key(): void
    {
        // (let [{n "name"} x]) — the same order with a string key.
        $binding = Phel::map(Symbol::create('n'), 'name');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));

        self::assertEquals([
            [Symbol::createGenerated('__phel_1'), MapBindingForms::lookupSource(Symbol::create('x'))],
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    'name',
                ]),
            ],
            [Symbol::create('n'), Symbol::createGenerated('__phel_2')],
        ], $bindings);
    }

    public function test_binding_first_pair_binds_a_nested_map_pattern(): void
    {
        // (let [{{:keys [c]} :inner} x]) — the shape reported in #3115.
        $binding = Phel::map(
            Phel::map(Keyword::create('keys'), Phel::vector([Symbol::create('c')])),
            Keyword::create('inner'),
        );

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));

        // The inner pattern destructures the value read at :inner, so `c` ends
        // up bound and the lookup chain runs :inner then :c.
        self::assertSame('c', array_last($bindings)[0]->getName());
        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                Symbol::createGenerated('__phel_1'),
                Keyword::create('inner'),
            ]),
            $bindings[1][1],
        );
    }

    public function test_ambiguous_pair_keeps_the_key_first_meaning(): void
    {
        // (let [{k v} x]) — both sides bind, so the lookup key stays whatever
        // `k` evaluates to, as it did before Clojure order was accepted.
        $binding = Phel::map(Symbol::create('k'), Symbol::create('v'));

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));

        self::assertEquals(
            Phel::list([
                Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                Symbol::createGenerated('__phel_1'),
                Symbol::create('k'),
            ]),
            $bindings[1][1],
        );
        self::assertEquals([Symbol::create('v'), Symbol::createGenerated('__phel_2')], $bindings[2]);
    }

    public function test_key_first_pair_reports_the_binding_first_spelling(): void
    {
        $this->startCapturingDeprecations();

        $bindings = [];
        $this->deconstructor->deconstruct(
            $bindings,
            $this->located(Phel::map(Keyword::create('name'), Symbol::create('n'))),
            Symbol::create('x'),
        );

        $captured = $this->capturedDeprecations();
        self::assertCount(1, $captured);
        self::assertStringContainsString('{:name n}', $captured[0]);
        self::assertStringContainsString('{n :name}', $captured[0]);
        self::assertStringContainsString('/app/user.phel:7', $captured[0]);
    }

    public function test_ambiguous_pair_reports_that_it_stays_key_first(): void
    {
        $this->startCapturingDeprecations();

        $bindings = [];
        $this->deconstructor->deconstruct(
            $bindings,
            $this->located(Phel::map(Symbol::create('k'), Symbol::create('v'))),
            Symbol::create('x'),
        );

        $captured = $this->capturedDeprecations();
        self::assertCount(1, $captured);
        self::assertStringContainsString('Ambiguous map destructuring pair {k v}', $captured[0]);
    }

    public function test_binding_first_pair_reports_nothing(): void
    {
        $this->startCapturingDeprecations();

        $bindings = [];
        $this->deconstructor->deconstruct(
            $bindings,
            $this->located(Phel::map(Symbol::create('n'), Keyword::create('name'))),
            Symbol::create('x'),
        );

        self::assertSame([], $this->capturedDeprecations());
    }

    public function test_pair_that_binds_nothing_is_rejected_with_both_spellings(): void
    {
        // (let [{:a :b} x]) — a keyword cannot be bound either way round.
        $binding = Phel::map(Keyword::create('a'), Keyword::create('b'));

        try {
            $bindings = [];
            $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
            self::fail('Expected AnalyzerException');
        } catch (AnalyzerException $analyzerException) {
            self::assertStringContainsString('{:a :b} binds anything', $analyzerException->getMessage());
            self::assertStringContainsString('{local :key}', $analyzerException->getMessage());
            self::assertStringContainsString('{:key local}', $analyzerException->getMessage());
        }
    }

    public function test_keys_directive_requires_a_vector(): void
    {
        // (let [{:keys foo} x]) — missing the vector around the keys.
        $binding = Phel::map(
            Keyword::create('keys'),
            Symbol::create('foo'),
        );

        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('`{:keys [...]}` expects a vector of symbols');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
    }

    public function test_strs_directive_requires_a_vector(): void
    {
        $binding = Phel::map(
            Keyword::create('strs'),
            Symbol::create('foo'),
        );

        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('`{:strs [...]}` expects a vector of symbols');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
    }

    public function test_syms_directive_requires_a_vector(): void
    {
        $binding = Phel::map(
            Keyword::create('syms'),
            Symbol::create('foo'),
        );

        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('`{:syms [...]}` expects a vector of symbols');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
    }

    public function test_namespaced_directive_names_itself_in_the_shape_error(): void
    {
        $binding = Phel::map(
            Keyword::create('keys', 'my'),
            Symbol::create('foo'),
        );

        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('`{:my/keys [...]}` expects a vector of symbols');

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
    }

    #[DataProvider('provideInvalidDirectiveEntries')]
    public function test_directive_rejects_an_entry_it_cannot_bind(Keyword $directive, mixed $entry, string $message): void
    {
        $binding = Phel::map($directive, Phel::vector([$entry]));

        try {
            $bindings = [];
            $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
            self::fail('Expected an AnalyzerException');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame($message, $analyzerException->getMessage());
            self::assertSame(ErrorCode::BINDING_ERROR, $analyzerException->getErrorCode());
        }
    }

    public static function provideInvalidDirectiveEntries(): iterable
    {
        yield 'int in :keys' => [Keyword::create('keys'), 1, '`{:keys [...]}` expects a vector of symbols, got 1'];
        yield 'string in :syms' => [Keyword::create('syms'), 'a', '`{:syms [...]}` expects a vector of symbols, got "a"'];
        yield 'keyword in :strs' => [Keyword::create('strs'), Keyword::create('a'), '`{:strs [...]}` expects a vector of symbols, got :a'];
        yield 'vector in :keys' => [Keyword::create('keys'), Phel::vector([Symbol::create('a')]), '`{:keys [...]}` expects a vector of symbols, got [a]'];
    }

    public function test_or_requires_a_map(): void
    {
        $binding = Phel::map(
            Keyword::create('keys'),
            Phel::vector([Symbol::create('a')]),
            Keyword::create('or'),
            5,
        );

        try {
            $bindings = [];
            $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));
            self::fail('Expected an AnalyzerException');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame('`{:or {...}}` expects a map of defaults, got 5', $analyzerException->getMessage());
            self::assertSame(ErrorCode::BINDING_ERROR, $analyzerException->getErrorCode());
        }
    }

    #[DataProvider('provideNamespacedDirectiveEntries')]
    public function test_namespaced_directive_binds_the_name_part_to_the_qualified_key(
        Keyword $directive,
        Keyword|Symbol $entry,
        mixed $expectedLookupKey,
    ): void {
        $binding = Phel::map($directive, Phel::vector([$entry]));

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));

        self::assertEquals([
            [Symbol::createGenerated('__phel_1'), MapBindingForms::lookupSource(Symbol::create('x'))],
            [
                Symbol::createGenerated('__phel_2'),
                Phel::list([
                    Symbol::create(Symbol::NAME_PHP_ARRAY_GET),
                    Symbol::createGenerated('__phel_1'),
                    $expectedLookupKey,
                ]),
            ],
            [Symbol::create('a'), Symbol::createGenerated('__phel_2')],
        ], $bindings);
    }

    /**
     * @return iterable<string, array{Keyword, Keyword|Symbol, mixed}>
     */
    public static function provideNamespacedDirectiveEntries(): iterable
    {
        $quoted = static fn(?string $ns): mixed => Phel::list([
            Symbol::create(Symbol::NAME_QUOTE),
            Symbol::createForNamespace($ns, 'a'),
        ]);

        yield '{:my/keys [a]} reads :my/a' => [Keyword::create('keys', 'my'), Symbol::create('a'), Keyword::create('a', 'my')];
        yield '{::keys [a]} reads the reader-qualified key' => [Keyword::create('keys', 'user'), Symbol::create('a'), Keyword::create('a', 'user')];
        yield '{:keys [my/a]} reads :my/a' => [Keyword::create('keys'), Symbol::create('my/a'), Keyword::create('a', 'my')];
        yield '{:keys [:my/a]} reads :my/a' => [Keyword::create('keys'), Keyword::create('a', 'my'), Keyword::create('a', 'my')];
        yield '{:keys [:a]} reads :a' => [Keyword::create('keys'), Keyword::create('a'), Keyword::create('a')];
        yield '{:other/keys [my/a]} lets the directive win' => [Keyword::create('keys', 'other'), Symbol::create('my/a'), Keyword::create('a', 'other')];
        yield "{:my/syms [a]} reads 'my/a" => [Keyword::create('syms', 'my'), Symbol::create('a'), $quoted('my')];
        yield "{:syms [my/a]} reads 'my/a" => [Keyword::create('syms'), Symbol::create('my/a'), $quoted('my')];
        yield '{:my/strs [a]} reads "a"' => [Keyword::create('strs', 'my'), Symbol::create('a'), 'a'];
    }

    public function test_or_default_is_keyed_on_the_local_name_of_a_namespaced_key(): void
    {
        // (let [{:my/keys [a] :or {a 1}} x])
        $binding = Phel::map(
            Keyword::create('keys', 'my'),
            Phel::vector([Symbol::create('a')]),
            Keyword::create('or'),
            Phel::map(Symbol::create('a'), 1),
        );

        $bindings = [];
        $this->deconstructor->deconstruct($bindings, $binding, Symbol::create('x'));

        $key = Keyword::create('a', 'my');
        self::assertEquals([
            Symbol::createGenerated('__phel_2'),
            Phel::list([
                Symbol::create(Symbol::NAME_IF),
                Phel::list([Symbol::createForNamespace('phel.core', 'contains?'), Symbol::createGenerated('__phel_1'), $key]),
                Phel::list([Symbol::create(Symbol::NAME_PHP_ARRAY_GET), Symbol::createGenerated('__phel_1'), $key]),
                1,
            ]),
        ], $bindings[1]);
    }

    /**
     * A deprecation is only reported against a form that knows where it was
     * written, and only when that file is the user's own.
     *
     * @param PersistentMapInterface<mixed, mixed> $binding
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    private function located(PersistentMapInterface $binding): PersistentMapInterface
    {
        return $binding->setStartLocation(new SourceLocation('/app/user.phel', 7, 3));
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use DateTimeImmutable;
use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\DefNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\QuoteNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\DefSymbol;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Printer\Printer;
use PhelTest\Support\CapturesCompilerWarningsTrait;
use PHPUnit\Framework\TestCase;

use function count;

final class DefSymbolTest extends TestCase
{
    use CapturesCompilerWarningsTrait;

    private AnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new Analyzer(new GlobalEnvironment());
    }

    protected function tearDown(): void
    {
        $this->stopCapturingCompilerWarnings();
    }

    public function test_def_over_an_existing_refer_warns_naming_both_vars(): void
    {
        $this->startCapturingCompilerWarnings();
        $this->analyzer->addRefers('user', [Symbol::create('doc')], Symbol::create('phel.repl'));

        new DefSymbol($this->analyzer)->analyze($this->locatedDefOf('doc'), NodeEnvironment::empty());

        $captured = $this->capturedCompilerWarnings();
        self::assertCount(1, $captured);
        self::assertStringContainsString("doc already refers to: #'phel.repl/doc", $captured[0]);
        self::assertStringContainsString("being replaced by: #'user/doc", $captured[0]);
    }

    public function test_def_without_a_colliding_refer_does_not_warn(): void
    {
        $this->startCapturingCompilerWarnings();
        $this->analyzer->addRefers('user', [Symbol::create('other')], Symbol::create('phel.repl'));

        new DefSymbol($this->analyzer)->analyze($this->locatedDefOf('doc'), NodeEnvironment::empty());

        self::assertSame([], $this->capturedCompilerWarnings());
    }

    public function test_rejects_a_name_qualified_with_another_namespace(): void
    {
        $list = Phel::list([Symbol::create(Symbol::NAME_DEF), Symbol::createForNamespace('other.ns', 'x'), 1]);

        try {
            new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
            self::fail('Expected an AnalyzerException');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame(
                "Can't def other.ns/x outside the current namespace, user. Use the bare name x.",
                $analyzerException->getMessage(),
            );
            self::assertSame(ErrorCode::INVALID_SPECIAL_FORM, $analyzerException->getErrorCode());
        }
    }

    public function test_accepts_a_name_qualified_with_the_current_namespace(): void
    {
        $list = Phel::list([Symbol::create(Symbol::NAME_DEF), Symbol::createForNamespace('user', 'x'), 1]);

        $defNode = new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('x', $defNode->getName()->getName());
    }

    /**
     * The reader splits a name ending in `/`, such as `test-/`, into a
     * namespace and an empty name, yet the whole symbol names one var.
     */
    public function test_accepts_a_name_ending_in_a_slash(): void
    {
        $list = Phel::list([Symbol::create(Symbol::NAME_DEF), Symbol::create('test-/'), 1]);

        $defNode = new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('test-/', $defNode->getName()->getFullName());
    }

    public function test_nested_def_is_allowed(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('outer'),
            Phel::list([
                Symbol::create(Symbol::NAME_DEF),
                Symbol::create('inner'),
                1,
            ]),
        ]);
        $defNode = new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('outer', $defNode->getName()->getName());
        self::assertInstanceOf(DefNode::class, $defNode->getInit());
        self::assertSame('inner', $defNode->getInit()->getName()->getName());
    }

    public function test_with_wrong_number_of_arguments(): void
    {
        $this->expectException(AnalyzerException::class);

        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
        ]);
        new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_def_without_value(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('baz'),
        ]);
        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertSame('baz', $defNode->getName()->getName());
        self::assertInstanceOf(LiteralNode::class, $defNode->getInit());
        self::assertNull($defNode->getInit()->getValue());
    }

    public function test_first_argument_must_be_symbol(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("First argument of 'def must be a Symbol, got string");

        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            'not a symbol',
            '2',
        ]);
        new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_false_init_value(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('$init must be an object, a scalar or null');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            [],
        ]);
        new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());
    }

    public function test_tagged_literal_object_init_value(): void
    {
        $instant = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            $instant,
        ]);

        $defNode = new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        $init = $defNode->getInit();
        self::assertInstanceOf(LiteralNode::class, $init);
        self::assertSame($instant, $init->getValue());
    }

    public function test_init_values(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            'any value',
        ]);
        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertEquals(
            new DefNode(
                $env,
                'user',
                Symbol::create('name'),
                new MapNode(
                    $env->withExpressionContext(),
                    [],
                ),
                new LiteralNode(
                    $env
                        ->withExpressionContext()
                        ->withDisallowRecurFrame()
                        ->withReturnInferenceDeferred(true),
                    'any value',
                ),
            ),
            $defNode,
        );
    }

    public function test_docstring(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            'my docstring',
            'any value',
        ]);
        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertEquals(
            new DefNode(
                $env,
                'user',
                Symbol::create('name'),
                new MapNode(
                    $env->withExpressionContext(),
                    [
                        new LiteralNode(
                            $env->withExpressionContext(),
                            Keyword::create('doc'),
                        ),
                        new LiteralNode(
                            $env->withExpressionContext(),
                            'my docstring',
                        ),
                    ],
                ),
                new LiteralNode(
                    $env
                        ->withExpressionContext()
                        ->withDisallowRecurFrame()
                        ->withReturnInferenceDeferred(true),
                    'any value',
                ),
            ),
            $defNode,
        );
    }

    public function test_meta_keyword(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            Keyword::create('private'),
            'any value',
        ]);
        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertEquals(
            new DefNode(
                $env,
                'user',
                Symbol::create('name'),
                new MapNode(
                    $env->withExpressionContext(),
                    [
                        new LiteralNode(
                            $env->withExpressionContext(),
                            Keyword::create('private'),
                        ),
                        new LiteralNode(
                            $env->withExpressionContext(),
                            true,
                        ),
                    ],
                ),
                new LiteralNode(
                    $env
                        ->withExpressionContext()
                        ->withDisallowRecurFrame()
                        ->withReturnInferenceDeferred(true),
                    'any value',
                ),
            ),
            $defNode,
        );
    }

    public function test_min_arity_from_multi_fn(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('f'),
            Phel::list([
                Symbol::create(Symbol::NAME_FN),
                Phel::list([
                    Phel::vector([]),
                    1,
                ]),
                Phel::list([
                    Phel::vector([
                        Symbol::create('x'),
                    ]),
                    Symbol::create('x'),
                ]),
            ]),
        ]);

        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        $meta = $defNode->getMeta()->getKeyValues();
        $found = false;
        $counter = count($meta);
        for ($i = 0; $i < $counter; $i += 2) {
            $key = $meta[$i];
            $value = $meta[$i + 1];
            if ($key instanceof LiteralNode && $key->getValue() === 'min-arity') {
                self::assertInstanceOf(LiteralNode::class, $value);
                self::assertSame(0, $value->getValue());
                $found = true;
            }
        }

        self::assertTrue($found, 'min-arity not found');
    }

    public function test_meta_table_keyword(): void
    {
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            Phel::map(Keyword::create('private'), true),
            'any value',
        ]);
        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertEquals(
            new DefNode(
                $env,
                'user',
                Symbol::create('name'),
                new MapNode(
                    $env->withExpressionContext(),
                    [
                        new LiteralNode(
                            $env->withExpressionContext(),
                            Keyword::create('private'),
                        ),
                        new LiteralNode(
                            $env->withExpressionContext(),
                            true,
                        ),
                    ],
                ),
                new LiteralNode(
                    $env
                        ->withExpressionContext()
                        ->withDisallowRecurFrame()
                        ->withReturnInferenceDeferred(true),
                    'any value',
                ),
            ),
            $defNode,
        );
    }

    public function test_invalid_meta(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Metadata must be a String, Keyword, Map, got int');

        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            1,
            'any value',
        ]);
        $env = NodeEnvironment::empty();
        new DefSymbol($this->analyzer)->analyze($list, $env);
    }

    public function test_arglists_for_single_arity_fn(): void
    {
        // (def my-fn (fn [x y] x))
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('my-fn'),
            Phel::list([
                Symbol::create(Symbol::NAME_FN),
                Phel::vector([
                    Symbol::create('x'),
                    Symbol::create('y'),
                ]),
                Symbol::create('x'),
            ]),
        ]);

        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertSame('([x y])', $this->findArglists($defNode));
    }

    public function test_arglists_for_variadic_fn(): void
    {
        // (def my-fn (fn [x & rest] x))
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('my-fn'),
            Phel::list([
                Symbol::create(Symbol::NAME_FN),
                Phel::vector([
                    Symbol::create('x'),
                    Symbol::create('&'),
                    Symbol::create('rest'),
                ]),
                Symbol::create('x'),
            ]),
        ]);

        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertSame('([x & rest])', $this->findArglists($defNode));
    }

    public function test_arglists_for_multi_arity_fn(): void
    {
        // (def f (fn ([] 1) ([x] x)))
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('f'),
            Phel::list([
                Symbol::create(Symbol::NAME_FN),
                Phel::list([
                    Phel::vector([]),
                    1,
                ]),
                Phel::list([
                    Phel::vector([
                        Symbol::create('x'),
                    ]),
                    Symbol::create('x'),
                ]),
            ]),
        ]);

        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertSame('([] [x])', $this->findArglists($defNode));
    }

    public function test_arglists_for_zero_arity_fn(): void
    {
        // (def my-fn (fn [] 42))
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('my-fn'),
            Phel::list([
                Symbol::create(Symbol::NAME_FN),
                Phel::vector([]),
                42,
            ]),
        ]);

        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertSame('([])', $this->findArglists($defNode));
    }

    public function test_no_arglists_for_non_fn_def(): void
    {
        // (def name "any value")
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('name'),
            'any value',
        ]);

        $env = NodeEnvironment::empty();
        $defNode = new DefSymbol($this->analyzer)->analyze($list, $env);

        self::assertNull($this->findArglists($defNode));
    }

    public function test_arglists_the_definition_spells_out_win(): void
    {
        // (def my-fn {:arglists '([coll])} (fn [x] x))
        $list = Phel::list([
            Symbol::create(Symbol::NAME_DEF),
            Symbol::create('my-fn'),
            Phel::map(Keyword::create('arglists'), Phel::list([
                Symbol::create(Symbol::NAME_QUOTE),
                Phel::list([Phel::vector([Symbol::create('coll')])]),
            ])),
            Phel::list([
                Symbol::create(Symbol::NAME_FN),
                Phel::vector([Symbol::create('x')]),
                Symbol::create('x'),
            ]),
        ]);

        $defNode = new DefSymbol($this->analyzer)->analyze($list, NodeEnvironment::empty());

        self::assertSame('([coll])', $this->findArglists($defNode));
    }

    /**
     * `(def <name> 1)` whose name symbol carries a location, which is what the
     * refer-shadow warning anchors on.
     *
     * @return PersistentListInterface<mixed>
     */
    private function locatedDefOf(string $name): PersistentListInterface
    {
        $nameSymbol = Symbol::create($name);
        $nameSymbol->setStartLocation(new SourceLocation('/app/user.phel', 1, 1));

        return Phel::list([Symbol::create(Symbol::NAME_DEF), $nameSymbol, 1]);
    }

    private function findArglists(DefNode $defNode): ?string
    {
        $meta = $defNode->getMeta()->getKeyValues();
        $counter = count($meta);
        for ($i = 0; $i < $counter; $i += 2) {
            $metaKey = $meta[$i];
            if ($metaKey instanceof LiteralNode && $metaKey->getValue() === Keyword::create('arglists')) {
                $value = $meta[$i + 1];
                self::assertInstanceOf(QuoteNode::class, $value);

                return Printer::readable()->print($value->getValue());
            }
        }

        return null;
    }
}

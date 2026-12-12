<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\DeconstructorInterface;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\LetSymbol;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;

final class LetSymbolTest extends TestCase
{
    private AnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new Analyzer(new GlobalEnvironment());
    }

    public function test_wrong_symbol_name(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("This is not a 'let.");

        $list = Phel::list([Symbol::create('unknown')]);
        $env = NodeEnvironment::empty();

        $analyzer = new LetSymbol($this->analyzer, $this->createStub(DeconstructorInterface::class));

        $analyzer->analyze($list, $env);
    }

    public function test_wrong_arguments(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Wrong number of arguments for 'let. Usage: (let [bindings] body ...)");

        $list = Phel::list([Symbol::create('let')]);
        $env = NodeEnvironment::empty();

        $this->analyzer->analyze($list, $env);
    }

    public function test_wrong_second_argument(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Binding parameter must be a vector');

        $list = Phel::list([Symbol::create('let'), 12]);
        $env = NodeEnvironment::empty();

        $this->analyzer->analyze($list, $env);
    }

    public function test_uneven_bindings(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Bindings must be a even number of parameters');

        $list = Phel::list([
            Symbol::create('let'),
            Phel::vector([12]),
        ]);
        $env = NodeEnvironment::empty();

        $this->analyzer->analyze($list, $env);
    }

    public function test_with_no_bindings(): void
    {
        $list = Phel::list([
            Symbol::create('let'),
            Phel::vector([]),
        ]);
        $env = NodeEnvironment::empty();

        $this->assertEquals(
            new LetNode($env, [], new DoNode($env, [], new LiteralNode($env, null)), false),
            $this->analyzer->analyze($list, $env),
        );
    }

    public function test_with_one_binding(): void
    {
        // The body is empty (analyser inserts an implicit `nil`), so the
        // binding `a` is unused and its literal init is pure — the
        // simplifier drops the binding entirely.
        //
        // `a` and its shadow still carry the inferred `^int`: the tag is
        // grafted before the body is analyzed, so a nested `let` can read it
        // (#3040), which is ahead of the simplifier deciding to drop this
        // binding. Dead metadata on a node that no longer exists, and no
        // `LocalVarNode` can reach it — the binding was dropped precisely
        // because nothing references it.
        Symbol::resetGen();
        $list = Phel::list([
            Symbol::create('let'),
            Phel::vector([
                Symbol::create('a'), 1,
            ]),
        ]);
        $env = NodeEnvironment::empty();

        $this->assertEquals(
            new LetNode(
                $env,
                [],
                new DoNode(
                    $env->withLocals([$this->intTagged('a')])
                        ->withShadowedLocal($this->intTagged('a'), $this->withIntTag(Symbol::createGenerated('__phel_local_1'))),
                    [],
                    new LiteralNode(
                        $env->withLocals([$this->intTagged('a')])
                            ->withShadowedLocal($this->intTagged('a'), $this->withIntTag(Symbol::createGenerated('__phel_local_1'))),
                        null,
                    ),
                ),
                false,
            ),
            $this->analyzer->analyze($list, $env),
        );
    }

    public function test_with_one_body_expression(): void
    {
        $list = Phel::list([
            Symbol::create('let'),
            Phel::vector([]),
            1,
        ]);
        $env = NodeEnvironment::empty();

        $this->assertEquals(
            new LetNode(
                $env,
                [],
                new DoNode(
                    $env,
                    [],
                    new LiteralNode($env, 1),
                ),
                false,
            ),
            $this->analyzer->analyze($list, $env),
        );
    }

    public function test_with_two_body_expression(): void
    {
        // The `do`-wrapped body has `1` as a pure literal in non-tail
        // position; the simplifier drops it, leaving the tail `2`.
        $list = Phel::list([
            Symbol::create('let'),
            Phel::vector([]),
            1,
            2,
        ]);
        $env = NodeEnvironment::empty()->withExpressionContext();

        $this->assertEquals(
            new LetNode(
                $env,
                [],
                new DoNode(
                    $env->withReturnContext(),
                    [],
                    new LiteralNode($env->withReturnContext(), 2),
                ),
                false,
            ),
            $this->analyzer->analyze($list, $env),
        );
    }

    /**
     * A symbol carrying the `^int` the `BindingTypeInferrer` grafts, so an
     * expected node tree compares equal to one built from a typed binding.
     */
    private function intTagged(string $name): Symbol
    {
        return $this->withIntTag(Symbol::create($name));
    }

    private function withIntTag(Symbol $symbol): Symbol
    {
        return $symbol->withMeta(Phel::map(Keyword::create('tag'), Symbol::create('int')));
    }
}

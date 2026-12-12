<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\BindingNode;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\RecurFrame;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\Binding\BindingValidator;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\LoopSymbol;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;

final class LoopSymbolTest extends TestCase
{
    private AnalyzerInterface $analyzer;

    protected function setUp(): void
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('phel.core', Symbol::create('first'));
        $env->addDefinition('phel.core', Symbol::create('next'));

        $this->analyzer = new Analyzer($env);
    }

    public function test_wrong_symbol_name(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("This is not a 'loop.");

        $list = Phel::list([Symbol::create('unknown')]);
        $env = NodeEnvironment::empty();

        new LoopSymbol($this->analyzer, new BindingValidator())->analyze($list, $env);
    }

    public function test_wrong_number_of_arguments(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage("Wrong number of arguments for 'loop. Usage: (loop [bindings] body ...)");

        $list = Phel::list([Symbol::create('loop')]);
        $env = NodeEnvironment::empty();

        $this->analyzer->analyze($list, $env);
    }

    public function test_wrong_binding_parameter(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Binding parameter must be a vector');

        $list = Phel::list([Symbol::create('loop'), 12]);
        $env = NodeEnvironment::empty();

        $this->analyzer->analyze($list, $env);
    }

    public function test_uneven_bindings(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->expectExceptionMessage('Bindings must be a even number of parameters');

        $list = Phel::list([
            Symbol::create('loop'),
            Phel::vector([12]),
        ]);
        $env = NodeEnvironment::empty();

        $this->analyzer->analyze($list, $env);
    }

    public function test_basic_loop(): void
    {
        $list = Phel::list([
            Symbol::create('loop'),
            Phel::vector([]),
        ]);
        $env = NodeEnvironment::empty();

        $this->assertEquals(
            new LetNode(
                $env,
                [],
                new DoNode(
                    $env->withAddedRecurFrame(new RecurFrame([])),
                    [],
                    new LiteralNode($env->withAddedRecurFrame(new RecurFrame([])), null),
                ),
                false,
            ),
            $this->analyzer->analyze($list, $env),
        );
    }

    public function test_loop_with_binding(): void
    {
        Symbol::resetGen();
        $list = Phel::list([
            Symbol::create('loop'),
            Phel::vector([
                Symbol::create('a'),
                1,
            ]),
        ]);
        $env = NodeEnvironment::empty();

        $this->assertEquals(
            new LetNode(
                $env,
                [
                    new BindingNode(
                        $env->withDisallowRecurFrame(),
                        $this->intTagged('a'),
                        $this->withIntTag(Symbol::createGenerated('__phel_local_1')),
                        new LiteralNode(
                            $env->withExpressionContext()->withDisallowRecurFrame()->withDisallowRecurFrame()->withBoundToBinding('a'),
                            1,
                        ),
                    ),
                ],
                new DoNode(
                    $env->withAddedRecurFrame(new RecurFrame([Symbol::create('a')], [Symbol::createGenerated('__phel_local_1')]))
                        ->withLocals([Symbol::create('a')])
                        ->withShadowedLocal(Symbol::create('a'), Symbol::createGenerated('__phel_local_1')),
                    [],
                    new LiteralNode(
                        $env->withAddedRecurFrame(new RecurFrame([Symbol::create('a')], [Symbol::createGenerated('__phel_local_1')]))
                            ->withLocals([Symbol::create('a')])
                            ->withShadowedLocal(Symbol::create('a'), Symbol::createGenerated('__phel_local_1')),
                        null,
                    ),
                ),
                false,
            ),
            $this->analyzer->analyze($list, $env),
        );
    }

    public function test_with_destruction(): void
    {
        Symbol::resetGen();
        $list = Phel::list([
            Symbol::create('loop'),
            Phel::vector([
                Phel::vector([Symbol::create('a')]),
                1,
            ]),
            1,
        ]);
        $env = NodeEnvironment::empty()->withExpressionContext();

        /** @var LetNode $node */
        $node = $this->analyzer->analyze($list, $env);
        $this->assertInstanceOf(LetNode::class, $node);
        $this->assertFalse($node->isLoop());
        $this->assertCount(1, $node->getBindings());

        /** @var DoNode $bodyNode */
        $bodyNode = $node->getBodyExpr();
        $this->assertInstanceOf(DoNode::class, $bodyNode);

        /** @var LetNode $letNode */
        $letNode = $bodyNode->getRet();
        $this->assertInstanceOf(LetNode::class, $letNode);
        $this->assertFalse($letNode->isLoop());
    }

    /**
     * A loop binding whose init types to a primitive (and that no `recur`
     * disagrees with) carries the inferred `:tag` — `BindingTypeInferrer`
     * grafts it onto the binding symbol, exactly as a hand-written `^int`.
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

<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\SpecialForm;

use Phel;
use Phel\Compiler\Application\Analyzer;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\ForeachNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\MapNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\ForeachSymbol;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\ErrorCode;
use PHPUnit\Framework\TestCase;

final class ForeachSymbolTest extends TestCase
{
    public function test_requires_at_least_two_arg(): void
    {
        $this->expectException(AbstractLocatedException::class);
        $this->expectExceptionMessage("Wrong number of arguments for 'foreach. Usage: (foreach [x coll] body ...)");

        // (foreach)
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
        ]);

        $this->analyze($list);
    }

    public function test_rejects_a_qualified_value_name(): void
    {
        $this->assertRejectsQualifiedName(Phel::vector([
            Symbol::createForNamespace('foo', 'x'),
            Phel::vector([1]),
        ]));
    }

    public function test_rejects_a_qualified_key_name(): void
    {
        $this->assertRejectsQualifiedName(Phel::vector([
            Symbol::createForNamespace('foo', 'x'),
            Symbol::create('v'),
            Phel::vector([1]),
        ]));
    }

    public function test_first_arg_must_be_a_vector(): void
    {
        $this->expectException(AbstractLocatedException::class);
        $this->expectExceptionMessage("First argument of 'foreach must be a vector.");

        // (foreach x)
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Symbol::create('x'),
        ]);

        $this->analyze($list);
    }

    public function test_arg_for_vector_can_not_be1(): void
    {
        $this->expectException(AbstractLocatedException::class);
        $this->expectExceptionMessage("Vector of 'foreach must have exactly two or three elements.");

        // (foreach [x])
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Phel::vector([
                Symbol::create('x'),
            ]),
        ]);

        $this->analyze($list);
    }

    public function test_value_symbol_from_vector_with2_args(): void
    {
        // (foreach [x []])
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Phel::vector([
                Symbol::create('x'),
                Phel::vector([]),
            ]),
            Symbol::create('x'),
        ]);

        Symbol::resetGen();
        $env = NodeEnvironment::empty();
        $bodyEnv = $env
            ->withLocalAndShadow(Symbol::create('x'), Symbol::createGenerated('__phel_local_1'))
            ->withDisallowRecurFrame();

        self::assertEquals(
            new ForeachNode(
                $env,
                new DoNode($bodyEnv, [], new LocalVarNode($bodyEnv, Symbol::createGenerated('__phel_local_1'))),
                new VectorNode($env->withExpressionContext(), []),
                Symbol::createGenerated('__phel_local_1'),
            ),
            $this->analyze($list),
        );
    }

    public function test_deconstrution_with_two_args(): void
    {
        // (foreach [[x] []])
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Phel::vector([
                Phel::vector([Symbol::create('x')]),
                Phel::vector([]),
            ]),
            Symbol::create('x'),
        ]);

        $node = $this->analyze($list);
        self::assertInstanceOf(LetNode::class, $node->getBodyExpr());
    }

    public function test_value_symbol_vector_with3_args(): void
    {
        // (foreach [key value {}])
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Phel::vector([
                Symbol::create('key'),
                Symbol::create('value'),
                Phel::map(),
            ]),
            Symbol::create('key'),
        ]);

        Symbol::resetGen();
        $env = NodeEnvironment::empty();
        $bodyEnv = $env
            ->withLocalAndShadow(Symbol::create('value'), Symbol::createGenerated('__phel_local_1'))
            ->withLocalAndShadow(Symbol::create('key'), Symbol::createGenerated('__phel_local_2'))
            ->withDisallowRecurFrame();

        self::assertEquals(
            new ForeachNode(
                $env,
                new DoNode($bodyEnv, [], new LocalVarNode($bodyEnv, Symbol::createGenerated('__phel_local_2'))),
                new MapNode($env->withExpressionContext(), []),
                Symbol::createGenerated('__phel_local_1'),
                Symbol::createGenerated('__phel_local_2'),
            ),
            $this->analyze($list),
        );
    }

    public function test_deconstrution_with_three_args(): void
    {
        // (foreach [[key] [value] []])
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Phel::vector([
                Phel::vector([Symbol::create('key')]),
                Phel::vector([Symbol::create('value')]),
                Phel::vector([]),
            ]),
            Symbol::create('key'),
        ]);

        $node = $this->analyze($list);
        self::assertInstanceOf(LetNode::class, $node->getBodyExpr());
    }

    public function test_arg_for_vector_can_not_be4(): void
    {
        $this->expectException(AbstractLocatedException::class);
        $this->expectExceptionMessage("Vector of 'foreach must have exactly two or three elements.");

        // (foreach [x y z {}])
        $list = Phel::list([
            Symbol::create(Symbol::NAME_FOREACH),
            Phel::vector([
                Symbol::create('x'),
                Symbol::create('y'),
                Symbol::create('z'),
                Phel::map(),
            ]),
        ]);

        $this->analyze($list);
    }

    private function assertRejectsQualifiedName(PersistentVectorInterface $bindings): void
    {
        try {
            $this->analyze(Phel::list([Symbol::create(Symbol::NAME_FOREACH), $bindings, 1]));
            self::fail('Expected an AbstractLocatedException');
        } catch (AbstractLocatedException $locatedException) {
            self::assertStringStartsWith("Can't bind qualified name: foo/x.", $locatedException->getMessage());
            self::assertSame(ErrorCode::BINDING_ERROR, $locatedException->getErrorCode());
        }
    }

    private function analyze(PersistentListInterface $list): ForeachNode
    {
        $env = new GlobalEnvironment();
        $env->addDefinition('phel.core', Symbol::create('first'));
        $env->addDefinition('phel.core', Symbol::create('next'));

        $analyzer = new Analyzer($env);

        return new ForeachSymbol($analyzer)->analyze($list, NodeEnvironment::empty());
    }
}

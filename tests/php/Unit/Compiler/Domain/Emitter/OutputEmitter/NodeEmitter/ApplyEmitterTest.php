<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\CompilerFactory;
use Phel\Compiler\Domain\Analyzer\Ast\ApplyNode;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\ApplyEmitter;
use Phel\Lang\Symbol;
use PHPUnit\Framework\TestCase;

use const PHP_EOL;

final class ApplyEmitterTest extends TestCase
{
    private ApplyEmitter $applyEmitter;

    protected function setUp(): void
    {
        $outputEmitter = new CompilerFactory()
            ->createOutputEmitter();

        $this->applyEmitter = new ApplyEmitter($outputEmitter);
    }

    public function test_php_var_node_and_fn_node_is_infix(): void
    {
        $node = new PhpVarNode(NodeEnvironment::empty(), '+');
        $args = [
            new VectorNode(NodeEnvironment::empty()->withExpressionContext(), [
                new LiteralNode(NodeEnvironment::empty()->withExpressionContext(), 2),
                new LiteralNode(NodeEnvironment::empty()->withExpressionContext(), 3),
                new LiteralNode(NodeEnvironment::empty()->withExpressionContext(), 4),
            ]),
        ];

        $applyNode = new ApplyNode(NodeEnvironment::empty(), $node, $args);
        $this->applyEmitter->emit($applyNode);

        $this->expectOutputString(
            '(static fn(...$args) => \count($args) === 1 ? null + $args[0] : \array_reduce(\array_slice($args, 1), static fn($a, $b) => ($a + $b), $args[0] ?? null))(...\Phel\Lang\Seq::toApplyArguments(\Phel::vector([2, 3, 4])));',
        );
    }

    public function test_php_var_node_but_no_infix(): void
    {
        $node = new PhpVarNode(NodeEnvironment::empty(), 'str');
        $args = [
            new LiteralNode(NodeEnvironment::empty()->withExpressionContext(), 'abc'),
            new VectorNode(NodeEnvironment::empty()->withExpressionContext(), [
                new LiteralNode(NodeEnvironment::empty()->withExpressionContext(), 'def'),
            ]),
        ];

        $applyNode = new ApplyNode(NodeEnvironment::empty(), $node, $args);
        $this->applyEmitter->emit($applyNode);

        $this->expectOutputString('str("abc", ...\Phel\Lang\Seq::toApplyArguments(\Phel::vector(["def"])));');
    }

    public function test_no_php_var_node(): void
    {
        $fnNode = new FnNode(
            NodeEnvironment::empty(),
            [Symbol::create('x')],
            new PhpVarNode(NodeEnvironment::empty()->withReturnContext(), 'x'),
            [],
            isVariadic: true,
            recurs: false,
        );

        $args = [
            new VectorNode(NodeEnvironment::empty()->withExpressionContext(), [
                new LiteralNode(NodeEnvironment::empty()->withExpressionContext(), 1),
            ]),
        ];

        $applyNode = new ApplyNode(NodeEnvironment::empty(), $fnNode, $args);
        $this->applyEmitter->emit($applyNode);

        $this->expectOutputString(str_replace("\n", PHP_EOL, '((function(...$x) {
  $x = \Phel::vector($x);
  return x;
});)(...\Phel\Lang\Seq::toApplyArguments(\Phel::vector([1])));'));
    }
}

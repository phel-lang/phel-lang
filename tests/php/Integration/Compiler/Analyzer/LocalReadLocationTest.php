<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Analyzer;

use Phel;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\CompilerFactory;
use Phel\Compiler\Domain\Analyzer\Ast\DoNode;
use Phel\Compiler\Domain\Analyzer\Ast\LetNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalReadLocationTest extends TestCase
{
    #[DataProvider('bindingForms')]
    public function test_each_read_maps_to_its_own_line(string $source, ?string $prelude = null): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        $compiler = new CompilerFacade();
        if ($prelude !== null) {
            $compiler->compile($prelude);
        }

        $stream = $compiler->lexString($source, 'local.phel');
        $parsed = $compiler->parseNext($stream);
        self::assertNotNull($parsed);
        $node = $compiler->analyze($compiler->read($parsed)->getAst(), NodeEnvironment::empty());

        self::assertInstanceOf(LetNode::class, $node);
        $body = $node->getBodyExpr();
        self::assertInstanceOf(DoNode::class, $body);
        $vector = $body->getRet();
        self::assertInstanceOf(VectorNode::class, $vector);
        $binding = $node->getBindings()[0];

        foreach ($vector->getArgs() as $index => $read) {
            self::assertInstanceOf(LocalVarNode::class, $read);
            self::assertSame($read->getEnv()->getShadowed($binding->getSymbol()), $read->getName());
            self::assertSame('int', $read->getInferredType());
            $emitter = new CompilerFactory()->createOutputEmitter();
            $emitter->captureNodeAsExpression($read);
            $mappings = $emitter->getSourceMapState()->getMappings();
            self::assertSame($index * 3, $mappings[0]['original']['line']);
            self::assertSame($binding->getSymbol()->getStartLocation(), $read->getName()->getStartLocation());
        }
    }

    /**
     * @return iterable<array{string, 1?: string}>
     */
    public static function bindingForms(): iterable
    {
        yield 'let' => ["(let [a 1] [a\n\n\n a])"];
        yield 'loop' => ["(loop [a 1] [a\n\n\n a])"];
        yield 'macro' => [
            "(let [a 1] [(local-read)\n\n\n (local-read)])",
            '(ns local.macro) (def held (quote a)) (def ^:macro local-read (fn [& _] held))',
        ];
    }
}

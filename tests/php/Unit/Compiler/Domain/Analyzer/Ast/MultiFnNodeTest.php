<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Domain\Analyzer\Ast;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\FnNode;
use Phel\Compiler\Domain\Analyzer\Ast\LiteralNode;
use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_pop;
use function explode;
use function ltrim;
use function str_starts_with;

final class MultiFnNodeTest extends TestCase
{
    /**
     * @param list<string> $arities    `&a` is a `^:by-ref` parameter, `...` takes the rest
     * @param list<int>    $references
     * @param list<string> $lost
     */
    #[DataProvider('provideArities')]
    public function test_a_place_takes_a_reference_when_every_arity_that_has_it_agrees(array $arities, array $references, array $lost): void
    {
        $node = new MultiFnNode(NodeEnvironment::empty(), array_map($this->arity(...), $arities));

        self::assertSame($references, $node->getReferencePositions());
        self::assertSame($lost, array_map(static fn(Symbol $param): string => $param->getName(), $node->getLostReferences()));
    }

    public static function provideArities(): iterable
    {
        yield 'no references' => [['', 'a', 'a b ...'], [], []];
        yield 'each arity' => [['&a', '&a n', '&a n &b'], [0, 2], []];
        yield 'an arity without the place' => [['', 'a', 'a &b'], [1], []];
        yield 'one arity takes a value' => [['&a', 'a n'], [], ['a']];
        yield 'with the rest' => [['&a', '&a b', '&a b ...'], [0], []];
        yield 'only the variadic one has the place' => [['', '&a ...'], [0], []];
        yield 'the rest reaches the place' => [['a', 'a &b', 'a ...'], [], ['b']];
    }

    private function arity(string $params): FnNode
    {
        $names = $params === '' ? [] : explode(' ', $params);
        $isVariadic = $names !== [] && array_last($names) === '...';
        if ($isVariadic) {
            array_pop($names);
            $names[] = 'rest';
        }

        $env = NodeEnvironment::empty();

        return new FnNode(
            $env,
            array_map(static fn(string $name): Symbol => str_starts_with($name, '&')
                ? Symbol::create(ltrim($name, '&'))->withMeta(Phel::map(Keyword::create('by-ref'), true))
                : Symbol::create($name), $names),
            new LiteralNode($env, 1),
            [],
            $isVariadic,
            false,
        );
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Analyzer;

use Phel;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Ast\VectorNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * A class reached through an alias resolves to one stored symbol: the `:use`
 * target of the namespace, or a default alias such as `Keyword` that the whole
 * process shares. The source map takes each use's position from the node's
 * own symbol, so two uses must not end up at one location.
 */
final class ClassAliasLocationTest extends TestCase
{
    private CompilerFacade $compilerFacade;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        $this->compilerFacade = new CompilerFacade();
        // The `ns` form registers the default aliases.
        $this->analyze('(ns alias.location)');
    }

    public function test_each_use_of_a_default_alias_keeps_its_own_line(): void
    {
        self::assertSame([1, 4], $this->linesOfClassNames("[Keyword\n\n\n Keyword]"));
    }

    public function test_a_later_form_does_not_move_an_earlier_use(): void
    {
        $first = $this->analyze('[Keyword]');
        $this->analyze("[:later\n\n\n\n Keyword]");

        self::assertSame([1], $this->lines($first));
    }

    /**
     * @return list<int>
     */
    private function linesOfClassNames(string $source): array
    {
        return $this->lines($this->analyze($source));
    }

    private function analyze(string $source): AbstractNode
    {
        $stream = $this->compilerFacade->lexString($source, 'alias.phel');
        $parseTree = $this->compilerFacade->parseNext($stream);
        self::assertNotNull($parseTree);

        return $this->compilerFacade->analyze(
            $this->compilerFacade->read($parseTree)->getAst(),
            NodeEnvironment::empty(),
        );
    }

    /**
     * @return list<int>
     */
    private function lines(AbstractNode $vector): array
    {
        self::assertInstanceOf(VectorNode::class, $vector);

        return array_map(static function (mixed $arg): int {
            self::assertInstanceOf(PhpClassNameNode::class, $arg);

            return $arg->getName()->getStartLocation()?->getLine() ?? 0;
        }, $vector->getArgs());
    }
}

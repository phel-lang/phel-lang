<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Reader;

use Phel;
use Phel\Compiler\Application\Lexer;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;

use function get_debug_type;
use function is_scalar;
use function sprintf;

trait ReadsSourceTrait
{
    private CompilerFacadeInterface $compilerFacade;

    public static function setUpBeforeClass(): void
    {
        // We initialize the environment here because we don't want to let
        // others define the environment for us.
        GlobalEnvironmentSingleton::reset();
        GlobalEnvironmentSingleton::initialize();
        Phel::clear();
    }

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Symbol::resetGen();
        $this->compilerFacade = new CompilerFacade();
    }

    protected function tearDown(): void
    {
        DeprecationWarnings::reset();
    }

    private function read(string $string, bool $withLocation = true): float|bool|int|string|TypeInterface|null
    {
        $ast = $this->readAny($string, $withLocation);

        if ($ast === null || is_scalar($ast) || $ast instanceof TypeInterface) {
            return $ast;
        }

        self::fail(sprintf('Unexpected read result of type %s', get_debug_type($ast)));
    }

    private function readAny(string $string, bool $withLocation = true): mixed
    {
        Symbol::resetGen();
        $tokenStream = $this->compilerFacade->lexString($string, Lexer::DEFAULT_SOURCE, $withLocation);

        do {
            $parseTree = $this->compilerFacade->parseNext($tokenStream);
            if (!$parseTree instanceof NodeInterface) {
                return null;
            }
        } while ($parseTree instanceof TriviaNodeInterface);

        return $this->compilerFacade->read($parseTree)->getAst();
    }

    private function withMeta(mixed $x, PersistentMapInterface $t): mixed
    {
        return $x->withMeta($t);
    }

    private function loc(TypeInterface $x, int $beginLine, int $beginColumn, int $endLine, int $endColumn): TypeInterface
    {
        return $x
            ->setStartLocation(new SourceLocation('string', $beginLine, $beginColumn))
            ->setEndLocation(new SourceLocation('string', $endLine, $endColumn));
    }
}

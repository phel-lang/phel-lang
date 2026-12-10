<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Evaluator;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RepeatEvaluationTest extends TestCase
{
    #[DataProvider('compilerEntryPoints')]
    public function test_repeating_a_definition_runs_it_again(string $method): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        BuildFacade::enableBuildMode();
        $compiler = new CompilerFacade();

        try {
            $compiler->{$method}('(def repeated 1)');
            self::assertSame(1, Phel::getDefinition('user', 'repeated'));

            $compiler->{$method}('(def repeated 2)');
            self::assertSame(2, Phel::getDefinition('user', 'repeated'));

            $compiler->{$method}('(def repeated 1)');
            self::assertSame(1, Phel::getDefinition('user', 'repeated'));
        } finally {
            BuildFacade::disableBuildMode();
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function compilerEntryPoints(): iterable
    {
        yield 'compile' => ['compile'];
        yield 'compile for cache' => ['compileForCache'];
        yield 'eval' => ['eval'];
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Integration\Nrepl;

use Phel;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Nrepl\NreplFactory;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NreplRepeatEvaluationTest extends TestCase
{
    #[DataProvider('definitionOperations')]
    public function test_a_repeated_definition_restores_the_original_value(string $operation, string $param): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);

        try {
            $dispatcher = new NreplFactory()->createOpDispatcher();
            foreach ([1, 2, 1] as $value) {
                $dispatcher->dispatch(['op' => $operation, $param => "(def repeated {$value})"]);
                self::assertSame($value, Phel::getDefinition('user', 'repeated'));
            }
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, false);
        }
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function definitionOperations(): iterable
    {
        yield 'eval' => ['eval', 'code'];
        yield 'load-file' => ['load-file', 'file'];
    }
}

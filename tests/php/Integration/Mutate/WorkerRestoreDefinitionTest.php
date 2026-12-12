<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mutate;

use Phel;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Mutate\MutateFactory;
use Phel\Run\RunFacade;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class WorkerRestoreDefinitionTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_mutant_gets_the_original_definition_back(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        $run = new RunFacade();
        $run->loadPhelNamespaces();

        $worker = new MutateFactory()->createWorkerSession();
        $worker->load([], ['user']);

        try {
            $original = '(def repeated 1)';
            $run->eval($original);
            $run->eval('(phel.test/deftest original-value (phel.test/is (= repeated 1)))');
            for ($i = 0; $i < 2; ++$i) {
                $outcome = $worker->mutant('user', '(def repeated 2)', $original);
                self::assertSame('killed', $outcome['verdict'], $outcome['detail'] ?? '');
                self::assertSame(1, Phel::getDefinition('user', 'repeated'));
            }
        } finally {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, false);
        }
    }
}

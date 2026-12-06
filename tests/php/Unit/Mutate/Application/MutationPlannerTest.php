<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mutate\Application;

use Phel\Mutate\Application\MutationPlanner;
use Phel\Mutate\Domain\MutateOptions;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\PathContainment;
use Phel\Shared\Process\GitChangedFiles;
use PHPUnit\Framework\TestCase;

final class MutationPlannerTest extends TestCase
{
    public function test_without_test_paths_windows_test_directories_select_their_namespaces_only(): void
    {
        $runFacade = $this->createStub(RunFacadeInterface::class);
        $runFacade->method('getDependenciesFromPaths')->willReturnOnConsecutiveCalls([
            new NamespaceInformation('C:\\p\\src\\app\\util.phel', 'app.util', []),
            new NamespaceInformation('C:\\p\\tests\\phel\\util_test.phel', 'app.util-test', ['app.util']),
            new NamespaceInformation('C:\\p\\tests\\phel-other\\util_test.phel', 'other.util-test', ['app.util']),
        ], []);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);
        $commandFacade->method('getTestDirectories')->willReturn(['C:\\p\\tests\\phel']);

        $plan = new MutationPlanner($runFacade, $commandFacade, new GitChangedFiles(), new PathContainment(windows: true))
            ->plan(new MutateOptions(paths: [__DIR__ . '/missing']));

        self::assertSame(['app.util-test'], $plan->testNamespaces);
    }
}

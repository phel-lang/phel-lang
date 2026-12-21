<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandUsedModules;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TestCommandUsedModulesTest extends TestCase
{
    private FixtureProjectHelper $project;

    #[Override]
    protected function setUp(): void
    {
        $this->project = FixtureProjectHelper::setUpProject(__DIR__);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->project->tearDownProject();
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function modes(): iterable
    {
        yield 'one process' => [[]];
        yield 'workers' => [['--parallel=2']];
    }

    /**
     * The runs after the first matter as much: a file from the cache reads a
     * module nobody loaded as null, and a run of one file loads fewer modules
     * than the run that filled the cache.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('modes')]
    public function test_only_the_modules_a_run_names_are_loaded(array $arguments): void
    {
        $runs = ['cold' => [[], 7], 'warm' => [[], 7], 'one file' => [['Fixtures/names_test.phel'], 1]];
        foreach ($runs as $run => [$paths, $passed]) {
            [$exitCode, $output] = $this->project->runPhelTest([...$arguments, ...$paths]);

            self::assertSame(0, $exitCode, $run . ': ' . $output);
            self::assertMatchesRegularExpression('/Passed:\s+' . $passed . '\b/', $output, $run);
        }
    }
}

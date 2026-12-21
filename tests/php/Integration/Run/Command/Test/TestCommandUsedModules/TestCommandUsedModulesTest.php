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
     * The second run matters as much as the first: a cached file reads a
     * module nobody loaded as null, so a miss can pass cold and fail warm.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('modes')]
    public function test_only_the_modules_a_run_names_are_loaded(array $arguments): void
    {
        foreach (['cold', 'warm'] as $cache) {
            [$exitCode, $output] = $this->project->runPhelTest($arguments);

            self::assertSame(0, $exitCode, $cache . ': ' . $output);
            self::assertMatchesRegularExpression('/Passed:\s+5\b/', $output, $cache);
        }
    }
}

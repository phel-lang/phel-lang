<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandParallelOrder;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function json_decode;

/**
 * Runs real workers. `ParallelStartOrderTest` covers the order itself with a
 * worker that only pretends.
 */
final class TestCommandParallelOrderTest extends TestCase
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

    public function test_a_dependent_never_leaks_into_the_namespace_it_requires(): void
    {
        foreach (['without times', 'with the times of the first run'] as $run) {
            [$exitCode, $output] = $this->project->runPhelTest(['--parallel=2']);
            self::assertSame(0, $exitCode, $run . ': ' . $output);

            $times = json_decode($this->project->contents('.phel/test-timings.json'), true);
            self::assertSame(['fixture.busy-test', 'fixture.counter-test', 'fixture.dependent-test'], array_keys($times), $run);
            self::assertGreaterThanOrEqual(1.5, $times['fixture.busy-test'], $run);
            self::assertGreaterThanOrEqual(0.2, $times['fixture.dependent-test'], $run);
        }
    }
}

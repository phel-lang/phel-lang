<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandProjectCoreRefer;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\TestCase;

final class TestCommandProjectCoreReferTest extends TestCase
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

    public function test_a_test_file_referring_from_core_runs_without_paths(): void
    {
        [$exitCode, $output] = $this->project->runPhelTest([]);

        self::assertSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('/Passed: 1/', $output);
    }
}

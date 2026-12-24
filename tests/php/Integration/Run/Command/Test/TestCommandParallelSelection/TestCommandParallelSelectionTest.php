<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandParallelSelection;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\TestCase;

final class TestCommandParallelSelectionTest extends TestCase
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

    public function test_only_namespaces_with_tests_go_to_a_worker(): void
    {
        [$exitCode, $output] = $this->project->runPhelTest(['--parallel=4']);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('Running 2 namespace(s) across 2 parallel worker(s)...', $output);
        self::assertMatchesRegularExpression('/Passed: +2/', $output);
        self::assertStringNotContainsString('printed while loading', $output, 'a serial run hides it, too');
    }

    public function test_a_project_namespace_under_the_library_prefix_still_runs(): void
    {
        [$exitCode, $output] = $this->project->runPhelTest(['--parallel=2', 'prefixed/router.phel', 'prefixed/user.phel']);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('FAIL in-a-project', $output);
    }

    public function test_a_file_that_does_not_compile_is_not_reported_as_no_match(): void
    {
        [$exitCode, $output] = $this->project->runPhelTest(['--parallel=2', 'prefixed/broken.phel']);

        self::assertSame(1, $exitCode, $output);
        self::assertStringNotContainsString('No tests matched', $output);
    }

    public function test_a_filter_that_matches_no_test_fails_as_in_a_serial_run(): void
    {
        foreach ([[], ['--parallel=2']] as $mode) {
            [$exitCode, $output] = $this->project->runPhelTest(['--filter=no-such-test', ...$mode]);

            self::assertSame(1, $exitCode, $output);
            self::assertStringContainsString('No tests matched the given paths or selectors.', $output);
        }
    }
}

<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandProjectDiscoveryError;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\TestCase;

final class TestCommandProjectDiscoveryErrorTest extends TestCase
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

    public function test_a_test_file_whose_ns_form_does_not_compile_fails_the_run(): void
    {
        [$exitCode, $output] = $this->project->runPhelTest([]);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('[PHEL003] Alias must be a Symbol, got nil', $output);
        self::assertStringContainsString('broken-test.phel:3', $output);
    }
}

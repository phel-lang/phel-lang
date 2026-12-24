<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandErrorReport;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function getenv;
use function putenv;

final class TestCommandErrorReportTest extends TestCase
{
    private FixtureProjectHelper $project;

    private string|false $ci;

    #[Override]
    protected function setUp(): void
    {
        $this->ci = getenv('CI');
        putenv('CI');
        $this->project = FixtureProjectHelper::setUpProject(__DIR__);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->project->tearDownProject();
        putenv($this->ci === false ? 'CI' : 'CI=' . $this->ci);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function serial_and_parallel(): iterable
    {
        yield 'serial' => [[]];
        yield 'parallel' => [['--parallel=1']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('serial_and_parallel')]
    public function test_an_error_names_the_lines_it_passed_through(array $arguments): void
    {
        [$exitCode, $output] = $this->project->runPhelTest($arguments);

        self::assertSame(1, $exitCode, $output);
        self::assertMatchesRegularExpression('/Error: +8\b/', $output);
        self::assertStringContainsString('#<unprintable: RuntimeException>', $output);
        self::assertStringContainsString('data: {:nested {:loop <PHP-Array ["n":"a", "b":<PHP-Array ["n":"b", "a":<PHP-Array [', $output);
        self::assertStringContainsString('with message: Could not save the user', $output);
        self::assertMatchesRegularExpression('/data: \{:v .{990,1010}\.\.\.\n/', $output);
        self::assertMatchesRegularExpression('#ERROR in-the-library \((\S*test1\.phel):11\)\n.*\n.*\n +with message: .*nil values\n +at: \1:5\n~~~#', $output);
        self::assertMatchesRegularExpression('#ERROR with-data .*\n.*\n.*\n +with message: User not found\n +at: \S*test1\.phel:8\n +data: \{:id 7\}\n#', $output);
        self::assertStringContainsString('with message: [PHEL401] Wrong number of args (1) passed to test-cmd-error-report.test1/add, expected 2', $output);
        self::assertMatchesRegularExpression('#ERROR outside-an-assertion \(\S*test1\.phel:19\)\n.*\n.*\n.*\n +at: (\S*test1\.phel):8\n +\1:20\n#', $output);
        self::assertStringContainsString('Add --last-failed to run only the failed tests again.', $output);
    }

    public function test_a_ci_runner_gets_no_hint_about_the_last_run(): void
    {
        putenv('CI=true');

        [, $output] = $this->project->runPhelTest([]);

        self::assertStringNotContainsString('--last-failed', $output);
    }
}

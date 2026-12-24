<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandBrokenFile;

use Override;
use PhelTest\Integration\Run\Command\Test\FixtureProjectHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TestCommandBrokenFileTest extends TestCase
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
    public static function serial_and_parallel(): iterable
    {
        yield 'serial' => [[]];
        yield 'parallel' => [['--parallel=2']];
    }

    /**
     * @param list<string> $mode
     */
    #[DataProvider('serial_and_parallel')]
    public function test_the_junit_report_holds_a_file_that_does_not_compile(array $mode): void
    {
        $process = $this->project->runWithSeparateStreams('test', '--reporter=junit-xml', ...$mode);

        self::assertSame(1, $process->exitCode, $process->stdout . $process->stderr);
        $xml = simplexml_load_string($process->stdout);
        self::assertNotFalse($xml, $process->stdout);
        self::assertSame('1', (string) $xml['errors']);
        $error = $xml->xpath('//testcase[@classname="test-cmd-broken-file.more.unresolved"]/error')[0] ?? null;
        self::assertNotNull($error, $process->stdout);
        self::assertSame('CompileError', (string) $error['type']);
        self::assertStringContainsString("Cannot resolve symbol 'nope'", (string) $error['message']);
    }

    public function test_tap_reports_the_file_and_keeps_each_description_on_one_line(): void
    {
        $process = $this->project->runWithSeparateStreams('test', '--reporter=tap');

        self::assertSame(1, $process->exitCode);
        self::assertStringContainsString("\nok 1 - passes: ctx \\# todo - line1 line2\n", $process->stdout);
        self::assertStringContainsString("\nnot ok 2 - test-cmd-broken-file.more.unresolved: Cannot resolve symbol 'nope'", $process->stdout);
        self::assertStringEndsWith("1..2\n", $process->stdout);
    }

    /**
     * @param list<string> $mode
     */
    #[DataProvider('serial_and_parallel')]
    public function test_a_missing_bracket_in_the_ns_form_fails_the_run(array $mode): void
    {
        $this->project->write('Fixtures/open-ns.phel', (string) file_get_contents(__DIR__ . '/broken/open-ns.phel'));

        [$exitCode, $output] = $this->project->runPhelTest($mode);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('open-ns.phel:1', $output);
    }

    public function test_an_error_before_the_run_leaves_stdout_to_the_reporter(): void
    {
        $this->project->write('Fixtures/open-ns.phel', (string) file_get_contents(__DIR__ . '/broken/open-ns.phel'));

        $process = $this->project->runWithSeparateStreams('test', '--reporter=junit-xml');

        self::assertSame(1, $process->exitCode);
        self::assertSame('', $process->stdout);
        self::assertStringContainsString('open-ns.phel:1', $process->stderr);
    }

    public function test_it_takes_a_directory_and_a_namespace(): void
    {
        [$exitCode, $output] = $this->project->runPhelTest(['test-cmd-broken-file.good']);
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('Passed: 1', $output);

        [$exitCode, $output] = $this->project->runPhelTest(['Fixtures/more']);
        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString("Cannot resolve symbol 'nope'", $output);

        [$exitCode, $output] = $this->project->runPhelTest(['no.such-namespace']);
        self::assertSame(2, $exitCode, $output);
        self::assertStringContainsString('Path not found: no.such-namespace', $output);
    }

    public function test_below_the_project_root_the_state_stays_at_the_root(): void
    {
        $test = $this->project->runIn('Fixtures', 'test', 'test-cmd-broken-file.good');
        $lint = $this->project->runIn('Fixtures', 'lint', 'good.phel');
        $format = $this->project->runIn('Fixtures/more', 'format', '--dry-run');

        self::assertSame(0, $test->exitCode, $test->stdout . $test->stderr);
        self::assertSame(0, $lint->exitCode, $lint->stdout . $lint->stderr);
        self::assertStringNotContainsString('Path not found: Fixtures', $format->stderr);
        self::assertFalse($this->project->has('Fixtures/.phel'));
        self::assertTrue($this->project->has('.phel/last-failed.txt'));
    }

    public function test_a_directory_without_a_test_file_is_not_the_whole_suite(): void
    {
        $this->project->write('Fixtures/more/.keep', '');
        $this->project->delete('Fixtures/more/unresolved.phel');

        [$exitCode, $output] = $this->project->runPhelTest(['Fixtures/more']);

        self::assertNotSame(0, $exitCode, $output);
        self::assertStringNotContainsString('Passed: 1', $output);
    }

    public function test_the_parallel_report_stays_valid_and_keeps_the_message(): void
    {
        $this->project->write('Fixtures/more/unresolved.phel', "(ns test-cmd-broken-file.more.unresolved)\n(throw (new RuntimeException (str (php/chr 27) \"[31m limit 1 <2 lost tail\")))\n");

        $process = $this->project->runWithSeparateStreams('test', '--parallel=2', '--reporter=junit-xml');

        $xml = simplexml_load_string($process->stdout);
        self::assertNotFalse($xml, $process->stdout);
        $case = $xml->xpath('//testcase[@classname="test-cmd-broken-file.more.unresolved"]')[0] ?? null;
        self::assertNotNull($case, $process->stdout);
        self::assertStringContainsString('limit 1 <2 lost tail', (string) $case->error['message']);
        self::assertStringEndsWith('unresolved.phel', (string) $case['file']);
    }

    public function test_a_build_passes_over_a_file_that_is_no_phel(): void
    {
        $this->project->write('Fixtures/odd.cljc', "(def m #js {:a 1})\n");
        $this->project->delete('Fixtures/more/unresolved.phel');

        [$exitCode, $output] = $this->project->runPhelTest([]);

        self::assertSame(0, $exitCode, $output);
    }
}

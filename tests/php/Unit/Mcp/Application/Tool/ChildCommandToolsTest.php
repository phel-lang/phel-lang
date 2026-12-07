<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application\Tool;

use Phel\Mcp\Application\Tool\AnalyzeTool;
use Phel\Mcp\Application\Tool\DocTool;
use Phel\Mcp\Application\Tool\EvalTool;
use Phel\Mcp\Application\Tool\ExplainTool;
use Phel\Mcp\Application\Tool\JunitSummary;
use Phel\Mcp\Application\Tool\LintTool;
use Phel\Mcp\Application\Tool\TestTool;
use Phel\Mcp\Application\Tool\WorkerClient;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use PhelTest\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function file_put_contents;
use function str_starts_with;
use function substr;
use function sys_get_temp_dir;

use const PHP_BINARY;

final class ChildCommandToolsTest extends TestCase
{
    private const string PASSING_JUNIT = '<?xml version="1.0" encoding="UTF-8"?><testsuites tests="1" failures="0" errors="0" skipped="0" time="0.0">'
        . '<testsuite name="app.t" tests="1" failures="0" errors="0" skipped="0" time="0.0"><testcase name="ok" classname="" file="t.phel" line="2"></testcase></testsuite></testsuites>';

    public function test_test_runs_junit_xml_into_a_file_with_the_filter_and_paths(): void
    {
        $runner = new FakePhelProcessRunner(static function (array $arguments): ProcessOutcome {
            foreach ($arguments as $argument) {
                if (str_starts_with($argument, '--output=')) {
                    file_put_contents(substr($argument, 9), self::PASSING_JUNIT);
                }
            }

            return new ProcessOutcome(0, '', 'Time: 0s');
        });

        $result = new TestTool($runner, new JunitSummary())->call(
            new ToolArguments(['paths' => ['src/phel/core.phel'], 'filter' => 'ok']),
            CancellationToken::none(),
        );

        $arguments = $runner->calls[0]['arguments'];
        self::assertSame(['test', '--reporter=junit-xml'], [$arguments[0], $arguments[1]]);
        self::assertSame(['--filter=ok', 'src/phel/core.phel'], [$arguments[3], $arguments[4]]);
        self::assertFalse($result->isError);
        self::assertSame(['passed' => true, 'counts' => ['tests' => 1, 'failures' => 0, 'errors' => 0, 'skipped' => 0], 'failed' => [], 'failedOmitted' => 0], $result->payload);
    }

    public function test_test_without_a_report_is_a_tool_error_with_the_log(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(2, '', 'Path does not exist'));

        $result = new TestTool($runner, new JunitSummary())->call(new ToolArguments(['paths' => ['src/phel/core.phel']]), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame('Path does not exist', $result->payload['log']);
    }

    public function test_test_refuses_a_path_that_reads_as_an_option(): void
    {
        $this->expectException(InvalidToolArgumentException::class);

        new TestTool(new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '', '')), new JunitSummary())
            ->call(new ToolArguments(['paths' => ['--coverage']]), CancellationToken::none());
    }

    public function test_test_without_paths_runs_the_configured_test_directories(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(2, '', 'no report'));

        new TestTool($runner, new JunitSummary())->call(new ToolArguments([]), CancellationToken::none());

        self::assertCount(3, $runner->calls[0]['arguments'], 'test, --reporter and --output only');
    }

    public function test_test_expands_a_directory_to_its_phel_files(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(2, '', 'no report'));

        new TestTool($runner, new JunitSummary())->call(new ToolArguments(['paths' => ['src/phel/core']]), CancellationToken::none());

        $files = array_slice($runner->calls[0]['arguments'], 3);
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            self::assertStringEndsWith('.phel', $file);
            self::assertStringContainsString(Paths::native('/src/phel/core/'), $file);
        }
    }

    public function test_test_skips_a_symlink_in_a_directory_that_points_outside_the_project(): void
    {
        $directory = 'build/mcp-symlink-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o755, true);
        $outsideTemp = tempnam(sys_get_temp_dir(), 'phel-outside-');
        $outside = $outsideTemp . '.phel';
        file_put_contents($outside, '(ns outside)');
        symlink($outside, $directory . '/link.phel');
        file_put_contents($directory . '/inside.phel', '(ns inside)');
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(2, '', 'no report'));

        try {
            new TestTool($runner, new JunitSummary())->call(new ToolArguments(['paths' => [$directory]]), CancellationToken::none());
        } finally {
            unlink($directory . '/link.phel');
            unlink($directory . '/inside.phel');
            rmdir($directory);
            unlink($outside);
            unlink($outsideTemp);
        }

        self::assertSame([Paths::native(realpath('build') . '/' . basename($directory) . '/inside.phel')], array_slice($runner->calls[0]['arguments'], 3));
    }

    #[DataProvider('pathsOutsideTheProject')]
    public function test_a_path_outside_the_project_is_refused(string $tool, string $argument, mixed $value): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '', ''));
        $instance = match ($tool) {
            'test' => new TestTool($runner, new JunitSummary()),
            'lint' => new LintTool($runner),
            default => new AnalyzeTool(new WorkerClient($runner, '_worker')),
        };

        try {
            $instance->call(new ToolArguments([$argument => $value]), CancellationToken::none());
            self::fail('expected the path to be refused');
        } catch (InvalidToolArgumentException $invalidToolArgumentException) {
            self::assertStringContainsString('outside the project directory', $invalidToolArgumentException->getMessage());
        }

        self::assertSame([], $runner->calls);
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function pathsOutsideTheProject(): iterable
    {
        yield 'test, parent' => ['test', 'paths', ['..']];
        yield 'lint, absolute' => ['lint', 'paths', [sys_get_temp_dir()]];
        yield 'analyze, a file elsewhere' => ['analyze', 'path', PHP_BINARY];
    }

    public function test_lint_passes_the_diagnostics_on_unchanged_even_when_it_exits_1(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(1, '[{"code":"phel/x","startLine":1}]', ''));

        $result = new LintTool($runner)->call(new ToolArguments(['paths' => ['src']]), CancellationToken::none());

        self::assertSame(['lint', '--format=json', 'src'], $runner->calls[0]['arguments']);
        self::assertFalse($result->isError);
        self::assertSame(['diagnostics' => [['code' => 'phel/x', 'startLine' => 1]], 'diagnosticsOmitted' => 0], $result->payload);
    }

    public function test_lint_reads_its_list_past_what_project_code_printed(): void
    {
        $stdout = "loading app.calc\n[not json\n" . '[{"code":"phel/x","startLine":1}]' . "\n";
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, $stdout, ''));

        $result = new LintTool($runner)->call(new ToolArguments([]), CancellationToken::none());

        self::assertFalse($result->isError);
        self::assertSame(['diagnostics' => [['code' => 'phel/x', 'startLine' => 1]], 'diagnosticsOmitted' => 0], $result->payload);
    }

    public function test_lint_reads_its_list_after_output_without_a_trailing_newline(): void
    {
        $stdout = 'raw [stdout' . '[{"code":"phel/x","startLine":1}]' . "\n";
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(1, $stdout, ''));

        $result = new LintTool($runner)->call(new ToolArguments([]), CancellationToken::none());

        self::assertSame(['diagnostics' => [['code' => 'phel/x', 'startLine' => 1]], 'diagnosticsOmitted' => 0], $result->payload);
    }

    public function test_lint_that_cannot_run_is_a_tool_error(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(2, '', 'Bad config'));

        $result = new LintTool($runner)->call(new ToolArguments([]), CancellationToken::none());

        self::assertSame(['lint', '--format=json'], $runner->calls[0]['arguments']);
        self::assertTrue($result->isError);
        self::assertSame('Bad config', $result->payload['log']);
    }

    public function test_explain_returns_the_catalog_entry(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '{"code":"PHEL001","title":"Undefined symbol"}', ''));

        $result = new ExplainTool($runner)->call(new ToolArguments(['code' => 'PHEL001']), CancellationToken::none());

        self::assertSame(['explain', 'PHEL001', '--format=json'], $runner->calls[0]['arguments']);
        self::assertSame(['code' => 'PHEL001', 'title' => 'Undefined symbol'], $result->payload);
    }

    public function test_explain_of_an_unknown_code_is_a_tool_error(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(2, '', 'Unknown error code "PHEL99999".'));

        $result = new ExplainTool($runner)->call(new ToolArguments(['code' => 'PHEL99999']), CancellationToken::none());

        self::assertTrue($result->isError);
        self::assertSame(['error' => 'Unknown error code "PHEL99999".'], $result->payload);
    }

    public function test_read_only_tools_say_so(): void
    {
        $runner = new FakePhelProcessRunner(static fn(): ProcessOutcome => new ProcessOutcome(0, '', ''));

        $worker = new WorkerClient($runner, '_worker');

        self::assertTrue(new ExplainTool($runner)->definition()['annotations']['readOnlyHint']);
        // These load or run project code.
        self::assertFalse(new LintTool($runner)->definition()['annotations']['readOnlyHint']);
        self::assertFalse(new TestTool($runner, new JunitSummary())->definition()['annotations']['readOnlyHint']);
        self::assertFalse(new AnalyzeTool($worker)->definition()['annotations']['readOnlyHint']);
        self::assertFalse(new DocTool($worker)->definition()['annotations']['readOnlyHint']);
        self::assertFalse(new EvalTool($worker)->definition()['annotations']['readOnlyHint']);
    }
}

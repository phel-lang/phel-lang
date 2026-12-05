<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\McpConfig;

use function file_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Runs `phel test --reporter=junit-xml` in a child process and summarizes
 * the JUnit document it writes to a file. A run that fails, or does not run
 * at all, is a result with `isError`.
 *
 * @internal
 */
final readonly class TestTool implements ToolInterface
{
    public const string NAME = 'test';

    public function __construct(
        private PhelProcessRunnerInterface $runner,
        private JunitSummary $junitSummary,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Run Phel tests',
            'description' => 'Run `phel test` in a child process: on the given test files or directories, or without paths on the '
                . 'configured test directories. Returns passed, the counts '
                . '(tests, failures, errors, skipped) and each failing test with its namespace, file, line and message. A failing '
                . 'run or a file that does not compile comes back with isError; the log then holds what the runner printed. '
                . 'Runs project code with the rights of the user.',
            'inputSchema' => ToolSchema::object([
                'paths' => ToolSchema::stringList('Test files or directories inside the project, relative to it. Default: the configured test directories.'),
                'filter' => ToolSchema::string('Run only tests whose name matches this substring or regex (`phel test --filter`).'),
                'timeoutSeconds' => ToolSchema::integer(
                    'Seconds before the run is stopped.',
                    1,
                    McpConfig::TEST_MAX_TIMEOUT_SECONDS,
                    McpConfig::TEST_DEFAULT_TIMEOUT_SECONDS,
                ),
            ]),
            'annotations' => ToolSchema::annotations('Run Phel tests', false),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $paths = CommandPaths::fromArguments($arguments, 'paths', required: false, expandDirectories: true);
        $filter = $arguments->optionalString('filter');
        $timeout = $arguments->optionalInt(
            'timeoutSeconds',
            McpConfig::TEST_DEFAULT_TIMEOUT_SECONDS,
            1,
            McpConfig::TEST_MAX_TIMEOUT_SECONDS,
        );

        $junitFile = (string) tempnam(sys_get_temp_dir(), 'phel-mcp-junit-');
        $command = ['test', '--reporter=junit-xml', '--output=' . $junitFile];
        if ($filter !== null && $filter !== '') {
            $command[] = '--filter=' . $filter;
        }

        try {
            $outcome = $this->runner->run([...$command, ...$paths], $timeout, $cancellation);
            $unfinished = ProcessFailure::unfinished($outcome, 'The test run', $timeout);
            if ($unfinished instanceof ToolResult) {
                return $unfinished;
            }

            $summary = $this->junitSummary->summarize((string) @file_get_contents($junitFile));
            if ($summary === null) {
                return ProcessFailure::noResult($outcome, 'The test run');
            }

            $passed = $outcome->exitCode === 0;
            $payload = ['passed' => $passed] + $summary;
            if (!$passed) {
                $payload['exitCode'] = $outcome->exitCode;
                $payload['log'] = TextLimit::tail($outcome->stderr . "\n" . $outcome->stdout);
            }

            return $passed ? ToolResult::success($payload) : ToolResult::failure($payload);
        } finally {
            @unlink($junitFile);
        }
    }
}

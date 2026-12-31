<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\ListLimit;
use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\McpConfig;

use function in_array;

/**
 * Runs `phel lint --format=json` in a child process and passes its
 * diagnostics on unchanged. Findings are the answer, not a failure: only a
 * run that cannot lint (exit 2, a bad config) is a result with `isError`.
 *
 * @internal
 */
final readonly class LintTool implements ToolInterface
{
    public const string NAME = 'lint';

    public function __construct(
        private PhelProcessRunnerInterface $runner,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Lint Phel code',
            'description' => 'Run `phel lint` on the given files or directories (default: the configured source directories) and '
                . 'return its diagnostics unchanged: code, severity, message, uri, 1-based startLine/startCol/endLine/endCol, '
                . 'errorCode, suggestions and fix. An empty list means clean. Lint loads required namespaces, so their '
                . 'top-level code runs, in a child process with a deadline.',
            'inputSchema' => ToolSchema::object([
                'paths' => ToolSchema::stringList('Files or directories to lint, relative to the project directory.'),
            ]),
            'annotations' => ToolSchema::annotations('Lint Phel code', false),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $paths = CommandPaths::fromArguments($arguments, 'paths', required: false);
        $timeout = McpConfig::LINT_TIMEOUT_SECONDS;
        $outcome = $this->runner->run(['lint', '--format=json', ...$paths], $timeout, $cancellation);

        $unfinished = ProcessFailure::unfinished($outcome, 'Lint', $timeout);
        if ($unfinished instanceof ToolResult) {
            return $unfinished;
        }

        $diagnostics = in_array($outcome->exitCode, [0, 1], true) ? TrailingJson::list($outcome->stdout) : null;
        if ($diagnostics === null) {
            return ProcessFailure::noResult($outcome, 'Lint');
        }

        return ToolResult::success(ListLimit::payload('diagnostics', $diagnostics, ListLimit::DIAGNOSTICS));
    }
}

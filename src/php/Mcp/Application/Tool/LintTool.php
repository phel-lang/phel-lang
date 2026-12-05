<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use JsonException;
use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\McpConfig;

use function array_is_list;
use function in_array;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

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
                . 'errorCode, suggestions and fix. An empty list means clean.',
            'inputSchema' => ToolSchema::object([
                'paths' => ToolSchema::stringList('Files or directories to lint, relative to the project directory.'),
            ]),
            'annotations' => ToolSchema::annotations('Lint Phel code', true),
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

        $diagnostics = in_array($outcome->exitCode, [0, 1], true) ? $this->decodeList($outcome->stdout) : null;
        if ($diagnostics === null) {
            return ProcessFailure::noResult($outcome, 'Lint');
        }

        return ToolResult::success(['diagnostics' => $diagnostics]);
    }

    /**
     * @return list<mixed>|null
     */
    private function decodeList(string $json): ?array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) && array_is_list($decoded) ? $decoded : null;
    }
}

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
use function count;
use function in_array;
use function is_array;
use function json_decode;
use function preg_split;
use function strpos;
use function substr;
use function trim;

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

        $diagnostics = in_array($outcome->exitCode, [0, 1], true) ? $this->decodeList($outcome->stdout) : null;
        if ($diagnostics === null) {
            return ProcessFailure::noResult($outcome, 'Lint');
        }

        return ToolResult::success(['diagnostics' => $diagnostics]);
    }

    /**
     * `phel lint --format=json` writes its list as the last line. Project
     * code the lint loads can print to stdout before it, so the list is the
     * last line that starts with `[`.
     *
     * @return list<mixed>|null
     */
    private function decodeList(string $stdout): ?array
    {
        $lines = preg_split('/\R/', trim($stdout)) ?: [];
        for ($i = count($lines) - 1; $i >= 0; --$i) {
            // Project output without a trailing newline runs into the list on
            // the same line, so try each `[` from the left.
            $offset = 0;
            while (($start = strpos($lines[$i], '[', $offset)) !== false) {
                $offset = $start + 1;
                try {
                    $decoded = json_decode(substr($lines[$i], $start), true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    continue;
                }

                if (is_array($decoded) && array_is_list($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }
}

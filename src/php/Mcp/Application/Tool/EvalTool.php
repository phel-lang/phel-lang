<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\WorkerTasks;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\McpConfig;

use function is_string;
use function trim;

/**
 * Evaluates code in a fresh `phel _mcp-worker` child (ADR 0024), so printed
 * output cannot reach the protocol stream, `(php/exit)` cannot end the
 * server and a runaway loop is stopped at the deadline. On a timeout the
 * result keeps what the code printed before it was stopped (ext-pcntl).
 *
 * @internal
 */
final readonly class EvalTool implements ToolInterface
{
    public const string NAME = 'eval';

    public function __construct(
        private WorkerClient $worker,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Evaluate Phel code',
            'description' => 'Evaluate Phel code in a fresh child process in the project directory and return the printed value '
                . '(readable form) and anything it printed. Each call starts from a clean runtime: definitions do not carry '
                . 'over between calls, so send the whole program, ns form and requires included. A compile or runtime error '
                . 'comes back with isError, its PHEL error code, phase, file, line and column. The process is stopped at '
                . 'timeoutSeconds; processes the code started that stay in its process group, background ones included, are stopped when the call ends (ext-posix). '
                . 'Runs with the rights of the user, like `phel run`; it is not a sandbox.',
            'inputSchema' => ToolSchema::object([
                'code' => ToolSchema::string('Phel source to evaluate. Several forms are allowed; the value of the last one is returned.'),
                'timeoutSeconds' => ToolSchema::integer(
                    'Seconds before the evaluation is stopped.',
                    1,
                    McpConfig::EVAL_MAX_TIMEOUT_SECONDS,
                    McpConfig::EVAL_DEFAULT_TIMEOUT_SECONDS,
                ),
            ], ['code']),
            'annotations' => ToolSchema::annotations('Evaluate Phel code', false),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $code = $arguments->requiredString('code');
        $timeout = $arguments->optionalInt(
            'timeoutSeconds',
            McpConfig::EVAL_DEFAULT_TIMEOUT_SECONDS,
            1,
            McpConfig::EVAL_MAX_TIMEOUT_SECONDS,
        );
        if (trim($code) === '') {
            return ToolResult::failureMessage('Argument "code" is empty.');
        }

        [$outcome, $payload] = $this->worker->run(WorkerTasks::EVAL, ['code' => $code], $timeout, $cancellation);

        return ProcessFailure::unfinished($outcome, 'Evaluation', $timeout)
            ?? $this->toResult($payload, $outcome->stdout, $outcome->stderr)
            ?? ProcessFailure::noResult($outcome, 'The evaluation process');
    }

    /**
     * The worker captures what the code prints; the child's stdout holds what
     * bypassed that capture (a direct write to `php://stdout`), so both count
     * as output, the bypassing writes first: two streams keep no common
     * order. What the child wrote to stderr (warnings, `php/STDERR`) comes
     * back as `stderr`.
     *
     * @param array<string, mixed>|null $payload
     */
    private function toResult(?array $payload, string $stdout, string $stderr): ?ToolResult
    {
        if ($payload === null) {
            return null;
        }

        $success = ($payload['success'] ?? false) === true;
        unset($payload['success']);
        $output = $payload['output'] ?? '';
        $payload['output'] = TextLimit::head($stdout . (is_string($output) ? $output : ''));
        $payload['stderr'] = TextLimit::tail($stderr);
        if (is_string($payload['value'] ?? null)) {
            $payload['value'] = TextLimit::head($payload['value']);
        }

        return $success ? ToolResult::success($payload) : ToolResult::failure($payload);
    }
}

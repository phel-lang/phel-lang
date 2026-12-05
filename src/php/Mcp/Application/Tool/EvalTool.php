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

use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_string;
use function json_decode;
use function sys_get_temp_dir;
use function tempnam;
use function trim;

use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * Evaluates code in a fresh `phel _mcp-eval-worker` child (ADR 0024), so
 * printed output cannot reach the protocol stream, `(php/exit)` cannot end
 * the server and a runaway loop is stopped at the deadline. The code and the
 * result travel through files: nothing depends on the child's stdout.
 *
 * @internal
 */
final readonly class EvalTool implements ToolInterface
{
    public const string NAME = 'eval';

    public function __construct(
        private PhelProcessRunnerInterface $runner,
        private string $workerCommand,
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
                . 'timeoutSeconds. Runs with the rights of the user, like `phel run`; it is not a sandbox.',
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

        $codeFile = (string) tempnam(sys_get_temp_dir(), 'phel-mcp-code-');
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'phel-mcp-result-');

        try {
            file_put_contents($codeFile, $code);
            $outcome = $this->runner->run([$this->workerCommand, $codeFile, $resultFile], $timeout, $cancellation);

            return ProcessFailure::unfinished($outcome, 'Evaluation', $timeout)
                ?? $this->toResult($this->readResult($resultFile), $outcome->stdout)
                ?? ProcessFailure::noResult($outcome, 'The evaluation process');
        } finally {
            @unlink($codeFile);
            @unlink($resultFile);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readResult(string $resultFile): ?array
    {
        $json = (string) @file_get_contents($resultFile);
        if ($json === '') {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        // The worker writes a JSON object; keep its named fields only.
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * The worker captures what the code prints; the child's stdout holds what
     * bypassed that capture (a direct write to `php://stdout`), so both count
     * as output.
     *
     * @param array<string, mixed>|null $payload
     */
    private function toResult(?array $payload, string $stdout): ?ToolResult
    {
        if ($payload === null) {
            return null;
        }

        $success = ($payload['success'] ?? false) === true;
        unset($payload['success']);
        $output = $payload['output'] ?? '';
        $payload['output'] = TextLimit::head($stdout . (is_string($output) ? $output : ''));
        if (is_string($payload['value'] ?? null)) {
            $payload['value'] = TextLimit::head($payload['value']);
        }

        return $success ? ToolResult::success($payload) : ToolResult::failure($payload);
    }
}

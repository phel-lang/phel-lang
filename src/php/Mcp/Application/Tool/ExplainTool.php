<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use JsonException;
use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\McpConfig;

use function is_array;
use function json_decode;
use function str_starts_with;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Runs `phel explain <code> --format=json` in a child process. An unknown
 * code (the command exits 2) is a result with `isError`.
 *
 * @internal
 */
final readonly class ExplainTool implements ToolInterface
{
    public const string NAME = 'explain';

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
            'title' => 'Explain a Phel error code',
            'description' => 'Explain a Phel error code (such as PHEL001, as reported by eval, analyze and lint) or a lint rule '
                . '(such as phel/unused-binding). Returns code, title, summary, example and fix.',
            'inputSchema' => ToolSchema::object([
                'code' => ToolSchema::string('The error code or lint rule to explain, e.g. PHEL001.'),
            ], ['code']),
            'annotations' => ToolSchema::annotations('Explain a Phel error code', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $code = trim($arguments->requiredString('code'));
        if ($code === '' || str_starts_with($code, '-')) {
            throw new InvalidToolArgumentException('Argument "code" must name an error code such as PHEL001.');
        }

        $timeout = McpConfig::EXPLAIN_TIMEOUT_SECONDS;
        $outcome = $this->runner->run(['explain', $code, '--format=json'], $timeout, $cancellation);
        $unfinished = ProcessFailure::unfinished($outcome, 'Explain', $timeout);
        if ($unfinished instanceof ToolResult) {
            return $unfinished;
        }

        if ($outcome->exitCode !== 0) {
            $message = trim($outcome->stderr . "\n" . $outcome->stdout);

            return ToolResult::failureMessage($message !== '' ? $message : 'Unknown error code ' . $code . '.');
        }

        try {
            $entry = json_decode($outcome->stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $entry = null;
        }

        /** @var array<string, mixed>|null $entry */
        return is_array($entry) ? ToolResult::success($entry) : ProcessFailure::noResult($outcome, 'Explain');
    }
}

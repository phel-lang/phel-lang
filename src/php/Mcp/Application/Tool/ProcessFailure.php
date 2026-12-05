<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\ToolResult;

use function sprintf;

/**
 * The results a child process tool returns when the child did not give an
 * answer: stopped at its deadline, cancelled, or ended without output.
 *
 * @internal
 */
final class ProcessFailure
{
    /**
     * The result for an outcome that did not finish, or null when it did.
     */
    public static function unfinished(ProcessOutcome $outcome, string $what, int $timeoutSeconds): ?ToolResult
    {
        if ($outcome->cancelled) {
            return ToolResult::failureMessage(sprintf(
                '%s was stopped before it finished: the request was cancelled, or the server is shutting down (stdin closed or a termination signal).',
                $what,
            ));
        }

        if ($outcome->timedOut) {
            return ToolResult::failure([
                'error' => sprintf('%s timed out after %d seconds; the child process was stopped.', $what, $timeoutSeconds),
                'timedOut' => true,
                'output' => TextLimit::tail($outcome->stdout),
            ]);
        }

        return null;
    }

    public static function noResult(ProcessOutcome $outcome, string $what): ToolResult
    {
        return ToolResult::failure([
            'error' => sprintf('%s ended without a result (exit code %d).', $what, $outcome->exitCode),
            'exitCode' => $outcome->exitCode,
            'output' => TextLimit::tail($outcome->stdout),
            'log' => TextLimit::tail($outcome->stderr),
        ]);
    }
}

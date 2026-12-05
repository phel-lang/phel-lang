<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Tool\ToolResult;

/**
 * Turns what a `_mcp-worker` task wrote into a tool result. The worker
 * writes `{"success": false, "error": ...}` when the task itself threw.
 *
 * @internal
 */
final class WorkerResult
{
    /**
     * @param array<string, mixed>|null $payload
     */
    public static function of(?array $payload): ?ToolResult
    {
        if ($payload === null) {
            return null;
        }

        if (($payload['success'] ?? null) === false) {
            unset($payload['success']);

            return ToolResult::failure($payload);
        }

        return ToolResult::success($payload);
    }
}

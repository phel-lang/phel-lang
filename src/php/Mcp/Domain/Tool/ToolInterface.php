<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Tool;

/**
 * One MCP tool. `definition()` is the entry `tools/list` returns; `call()`
 * runs it. A failure the agent can act on is a result with `isError`, never
 * an exception: an exception means the server itself failed.
 *
 * @internal
 */
interface ToolInterface
{
    public function name(): string;

    /**
     * @return array{name: string, title: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool|string>}
     */
    public function definition(): array;

    /**
     * @throws InvalidToolArgumentException when an argument has the wrong type or range
     */
    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult;
}

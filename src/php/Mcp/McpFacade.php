<?php

declare(strict_types=1);

namespace Phel\Mcp;

use Gacela\Framework\AbstractFacade;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Mcp\Infrastructure\Transport\ServerShutdown;

/**
 * @internal
 *
 * @extends AbstractFacade<McpFactory>
 */
#[ServiceMap(method: 'getFactory', className: McpFactory::class)]
final class McpFacade extends AbstractFacade
{
    /**
     * Serve MCP over newline-delimited JSON until the input stream closes.
     *
     * @param resource $input
     * @param resource $output
     */
    public function serve($input, $output, ?ServerShutdown $shutdown = null): void
    {
        $this->getFactory()
            ->createStdioServer()
            ->serve($input, $output, $shutdown);
    }

    /**
     * The child side of a tool that loads or runs project code: one task
     * (`eval`, `analyze`, `doc`) in a fresh `_mcp-worker` process.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function runWorkerTask(string $task, array $arguments): array
    {
        return $this->getFactory()
            ->createWorkerTasks()
            ->run($task, $arguments);
    }
}

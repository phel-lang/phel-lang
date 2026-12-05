<?php

declare(strict_types=1);

namespace Phel\Mcp;

use Gacela\Framework\AbstractFacade;
use Gacela\Framework\ServiceResolver\ServiceMap;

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
    public function serve($input, $output): void
    {
        $this->getFactory()
            ->createStdioServer()
            ->serve($input, $output);
    }

    /**
     * The child side of the `eval` tool: evaluate once and describe the result.
     *
     * @return array<string, mixed>
     */
    public function evaluate(string $code): array
    {
        return $this->getFactory()
            ->createEvalWorker()
            ->evaluate($code);
    }
}

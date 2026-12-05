<?php

declare(strict_types=1);

namespace Phel\Console\Infrastructure\Command;

use Phel\Console\Domain\ConsoleCommandProviderInterface;
use Phel\Mcp\Infrastructure\Command\McpCommand;
use Phel\Mcp\Infrastructure\Command\McpEvalWorkerCommand;
use Symfony\Component\Console\Command\LazyCommand;

/**
 * @internal
 */
final class McpCommands implements ConsoleCommandProviderInterface
{
    public function lazyCommands(): array
    {
        return [
            new LazyCommand(McpCommand::COMMAND_NAME, [], McpCommand::DESCRIPTION, false, static fn(): McpCommand => new McpCommand()),
            new LazyCommand(McpEvalWorkerCommand::COMMAND_NAME, [], McpEvalWorkerCommand::DESCRIPTION, true, static fn(): McpEvalWorkerCommand => new McpEvalWorkerCommand()),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Mcp\McpFacade;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function sprintf;

/**
 * @method McpFacade getFacade()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: McpFacade::class)]
final class McpCommand extends Command
{
    use ServiceResolverAwareTrait;

    public const string COMMAND_NAME = 'mcp';

    public const string DESCRIPTION = 'Experimental: serve Phel to coding agents as Model Context Protocol (MCP) tools over stdio.';

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription(self::DESCRIPTION)
            ->setHelp(<<<'HELP'
Starts an MCP server that reads JSON-RPC from stdin and answers on stdout,
one message per line, until stdin closes. Register it in your agent's MCP
config; you rarely run it by hand. Tools: eval, test, lint, explain, doc,
analyze, resolve, references, complete.

<info>Example:</info>
  <comment>claude mcp add phel -- vendor/bin/phel mcp</comment>   Register it with Claude Code
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->getFacade()->serve(STDIN, STDOUT);

            return self::SUCCESS;
        } catch (Throwable $throwable) {
            StandardError::of($output)->writeln(sprintf('<error>%s</error>', $throwable->getMessage()));

            return self::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Mcp\Infrastructure\Process\StaleTempFiles;
use Phel\Mcp\Infrastructure\Process\TerminationSignals;
use Phel\Mcp\Infrastructure\Transport\ServerShutdown;
use Phel\Mcp\McpConfig;
use Phel\Mcp\McpFacade;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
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

    /** Read by `bin/phel` before the config loads; the command itself ignores it. */
    public const string OPTION_PROJECT_DIR = 'project-dir';

    private const int SIGNAL_EXIT_BASE = 128;

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription(self::DESCRIPTION)
            ->setHelp(<<<'HELP'
Starts an MCP server that reads JSON-RPC from stdin and answers on stdout,
one message per line, until stdin closes. Register it in your agent's MCP
config; you rarely run it by hand. Tools: eval, test, lint, explain, doc,
analyze, resolve, references, complete.

It serves the project at --project-dir, or else the project the working
directory is in (a subdirectory finds its root). Every tool runs there.

<info>Example:</info>
  <comment>claude mcp add phel -- vendor/bin/phel mcp --project-dir "$PWD"</comment>   Register it with Claude Code
HELP)
            ->addOption(
                self::OPTION_PROJECT_DIR,
                null,
                InputOption::VALUE_REQUIRED,
                'Project directory to serve; bin/phel changes into it before the config loads',
            );
    }

    /**
     * A termination signal (ext-pcntl) stops the running child, removes its
     * temporary files and ends the server with 128 + the signal number.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        StaleTempFiles::remove(McpConfig::STALE_TEMP_FILE_SECONDS);
        $shutdown = new ServerShutdown(McpConfig::INPUT_CLOSED_GRACE_SECONDS);
        TerminationSignals::onTermination(static function (int $signal) use ($shutdown): void {
            $shutdown->signal($signal);
        });

        try {
            $this->getFacade()->serve(STDIN, STDOUT, $shutdown);
        } catch (Throwable $throwable) {
            StandardError::of($output)->writeln(sprintf('<error>%s</error>', $throwable->getMessage()));

            return self::FAILURE;
        } finally {
            TerminationSignals::restore();
        }

        $signal = $shutdown->signalled();

        return $signal === null ? self::SUCCESS : self::SIGNAL_EXIT_BASE + $signal;
    }
}

<?php

declare(strict_types=1);

namespace Phel\Mcp;

use Gacela\Framework\AbstractFactory;
use Gacela\Framework\ServiceResolver\ServiceMap;
use Phel\Mcp\Application\EvalWorker;
use Phel\Mcp\Application\McpRequestHandler;
use Phel\Mcp\Application\ProjectIndexCache;
use Phel\Mcp\Application\Tool\AnalyzeTool;
use Phel\Mcp\Application\Tool\CompleteTool;
use Phel\Mcp\Application\Tool\DocTool;
use Phel\Mcp\Application\Tool\EvalTool;
use Phel\Mcp\Application\Tool\ExplainTool;
use Phel\Mcp\Application\Tool\JunitSummary;
use Phel\Mcp\Application\Tool\LintTool;
use Phel\Mcp\Application\Tool\ReferencesTool;
use Phel\Mcp\Application\Tool\ResolveTool;
use Phel\Mcp\Application\Tool\TestTool;
use Phel\Mcp\Application\ToolRegistry;
use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Infrastructure\Command\McpEvalWorkerCommand;
use Phel\Mcp\Infrastructure\Process\PhelChildProcessRunner;
use Phel\Mcp\Infrastructure\Transport\StdioServer;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Process\PhelBinaryLocator;
use Phel\Shared\VersionResolver;

use const PHP_BINARY;

/**
 * @extends AbstractFactory<McpConfig>
 *
 * @internal
 */
#[ServiceMap(method: 'getConfig', className: McpConfig::class)]
final class McpFactory extends AbstractFactory
{
    public function createStdioServer(): StdioServer
    {
        return new StdioServer($this->createRequestHandler());
    }

    public function createRequestHandler(): McpRequestHandler
    {
        return new McpRequestHandler($this->createToolRegistry(), VersionResolver::current());
    }

    /**
     * The order here is the `tools/list` order.
     */
    public function createToolRegistry(): ToolRegistry
    {
        $runner = $this->createProcessRunner();
        $index = $this->createProjectIndexCache();
        $api = $this->getApiFacade();

        return new ToolRegistry([
            new EvalTool($runner, McpEvalWorkerCommand::COMMAND_NAME),
            new TestTool($runner, new JunitSummary()),
            new LintTool($runner),
            new ExplainTool($runner),
            new DocTool($api),
            new AnalyzeTool($api),
            new ResolveTool($api, $index),
            new ReferencesTool($api, $index),
            new CompleteTool($api, $index),
        ]);
    }

    public function createProcessRunner(): PhelProcessRunnerInterface
    {
        return new PhelChildProcessRunner(PHP_BINARY, PhelBinaryLocator::locate());
    }

    public function createProjectIndexCache(): ProjectIndexCache
    {
        return new ProjectIndexCache($this->getApiFacade(), $this->getCommandFacade());
    }

    public function createEvalWorker(): EvalWorker
    {
        return new EvalWorker($this->getRunFacade());
    }

    public function getApiFacade(): ApiFacadeInterface
    {
        return $this->getProvidedDependency(ApiFacadeInterface::class);
    }

    public function getRunFacade(): RunFacadeInterface
    {
        return $this->getProvidedDependency(RunFacadeInterface::class);
    }

    public function getCommandFacade(): CommandFacadeInterface
    {
        return $this->getProvidedDependency(CommandFacadeInterface::class);
    }
}

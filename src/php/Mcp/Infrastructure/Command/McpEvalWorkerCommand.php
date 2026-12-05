<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Mcp\McpFacade;
use Phel\Shared\ScalarCoercion;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function file_get_contents;
use function file_put_contents;
use function json_encode;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The child process of the `eval` tool: reads the code from one file,
 * evaluates it once and writes the result as JSON to the other. Files, not
 * stdout, carry both, so what the code prints cannot corrupt the result.
 *
 * @method McpFacade getFacade()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: McpFacade::class)]
final class McpEvalWorkerCommand extends Command
{
    use ServiceResolverAwareTrait;

    public const string COMMAND_NAME = '_mcp-eval-worker';

    public const string DESCRIPTION = 'Internal: evaluation worker of `phel mcp`. Not for direct use.';

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription(self::DESCRIPTION)
            ->setHidden(true)
            ->addArgument('code-file', InputArgument::REQUIRED, 'File holding the code to evaluate')
            ->addArgument('result-file', InputArgument::REQUIRED, 'File the JSON result is written to');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $codeFile = ScalarCoercion::toString($input->getArgument('code-file'));
        $resultFile = ScalarCoercion::toString($input->getArgument('result-file'));
        $code = @file_get_contents($codeFile);
        if ($code === false) {
            StandardError::of($output)->writeln(sprintf('<error>Cannot read %s</error>', $codeFile));

            return self::FAILURE;
        }

        $result = $this->getFacade()->evaluate($code);
        $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return file_put_contents($resultFile, $json) === false ? self::FAILURE : self::SUCCESS;
    }
}

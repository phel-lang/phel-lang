<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use JsonException;
use Phel\Mcp\Infrastructure\Process\TerminationSignals;
use Phel\Mcp\McpFacade;
use Phel\Shared\ScalarCoercion;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function file_get_contents;
use function file_put_contents;
use function ini_set;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function set_time_limit;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The child process of every tool that loads or runs project code (ADR
 * 0024). It reads `{"task", "arguments", "timeLimitSeconds"}` from one file
 * and writes the JSON result to the other. Files, not stdout, carry both, so
 * what project code prints cannot corrupt the result.
 *
 * - It sets its own memory limit from the request (`McpConfig::WORKER_MEMORY_LIMIT`),
 *   since `bin/phel` lifts it for compiles: runaway project code then ends
 *   with PHP's "Allowed memory size exhausted" instead of taking the machine.
 * - It sets its own time limit from the request, a few seconds past the
 *   server's deadline, so the limit does not depend on how `bin/phel`
 *   carries `-d` flags across its OPcache re-exec. Linux counts CPU time
 *   there, so it stops a busy loop, not a sleep; macOS (measured on arm64)
 *   and Windows count wall time, so it stops both.
 * - On SIGTERM (ext-pcntl) it exits, and PHP's shutdown flushes the output
 *   the evaluation had captured into stdout, so a timed-out `eval` still
 *   reports what it printed.
 *
 * @method McpFacade getFacade()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: McpFacade::class)]
final class McpWorkerCommand extends Command
{
    use ServiceResolverAwareTrait;

    public const string COMMAND_NAME = '_mcp-worker';

    public const string DESCRIPTION = 'Internal: child process of `phel mcp`. Not for direct use.';

    private const int SIGNAL_EXIT_CODE = 124;

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription(self::DESCRIPTION)
            ->setHidden(true)
            ->addArgument('request-file', InputArgument::REQUIRED, 'File holding the JSON request')
            ->addArgument('result-file', InputArgument::REQUIRED, 'File the JSON result is written to');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        TerminationSignals::onTermination(static function (): never {
            exit(self::SIGNAL_EXIT_CODE);
        });

        $requestFile = ScalarCoercion::toString($input->getArgument('request-file'));
        $resultFile = ScalarCoercion::toString($input->getArgument('result-file'));
        $request = $this->readRequest($requestFile);
        if ($request === null) {
            StandardError::of($output)->writeln(sprintf('<error>Cannot read the request in %s</error>', $requestFile));

            return self::FAILURE;
        }

        [$task, $arguments, $timeLimit, $memoryLimit] = $request;
        if ($timeLimit !== null) {
            set_time_limit($timeLimit);
        }

        if ($memoryLimit !== null) {
            // bin/phel lifts the limit for compiles; project code gets a ceiling.
            ini_set('memory_limit', $memoryLimit);
        }

        try {
            $result = $this->getFacade()->runWorkerTask($task, $arguments);
        } catch (Throwable $throwable) {
            $result = ['success' => false, 'error' => $throwable->getMessage()];
        }

        $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return file_put_contents($resultFile, $json) === false ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{string, array<string, mixed>, ?int, ?string}|null
     */
    private function readRequest(string $requestFile): ?array
    {
        try {
            $request = json_decode((string) @file_get_contents($requestFile), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($request) || !is_string($request['task'] ?? null) || !is_array($request['arguments'] ?? null)) {
            return null;
        }

        $arguments = [];
        foreach ($request['arguments'] as $name => $value) {
            if (is_string($name)) {
                $arguments[$name] = $value;
            }
        }

        $timeLimit = $request['timeLimitSeconds'] ?? null;
        $memoryLimit = $request['memoryLimit'] ?? null;

        return [
            $request['task'],
            $arguments,
            is_int($timeLimit) && $timeLimit > 0 ? $timeLimit : null,
            is_string($memoryLimit) && $memoryLimit !== '' ? $memoryLimit : null,
        ];
    }
}

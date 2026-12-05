<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use JsonException;
use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\McpConfig;

use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Runs one task in a fresh `_mcp-worker` child (ADR 0024): the request and
 * the result travel through temporary files, removed afterwards.
 *
 * @internal
 */
final readonly class WorkerClient
{
    public function __construct(
        private PhelProcessRunnerInterface $runner,
        private string $workerCommand,
    ) {}

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{ProcessOutcome, array<string, mixed>|null} the outcome, and the result when the worker wrote one
     */
    public function run(string $task, array $arguments, int $timeoutSeconds, CancellationToken $cancellation): array
    {
        $requestFile = (string) tempnam(sys_get_temp_dir(), 'phel-mcp-request-');
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'phel-mcp-result-');

        try {
            file_put_contents($requestFile, json_encode([
                'task' => $task,
                'arguments' => (object) $arguments,
                'timeLimitSeconds' => $timeoutSeconds + McpConfig::CHILD_TIME_LIMIT_GRACE_SECONDS,
                'memoryLimit' => McpConfig::WORKER_MEMORY_LIMIT,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $outcome = $this->runner->run([$this->workerCommand, $requestFile, $resultFile], $timeoutSeconds, $cancellation);

            return [$outcome, $this->readResult($resultFile)];
        } finally {
            @unlink($requestFile);
            @unlink($resultFile);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readResult(string $resultFile): ?array
    {
        $json = (string) @file_get_contents($resultFile);
        if ($json === '') {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        // The worker writes a JSON object; keep its named fields only.
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}

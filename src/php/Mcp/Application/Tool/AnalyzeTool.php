<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\WorkerTasks;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\McpConfig;

use function file_get_contents;
use function is_file;
use function realpath;
use function sprintf;

/**
 * Semantic analysis through the same `analyzeDaemonSource` call `api-daemon`
 * answers `analyzeSource` with. It loads the file's dependencies, which runs
 * their top-level code, so it runs in a `_mcp-worker` child with a deadline
 * (ADR 0024). Diagnostics are the answer: an error diagnostic is not a
 * failed call.
 *
 * @internal
 */
final readonly class AnalyzeTool implements ToolInterface
{
    public const string NAME = 'analyze';

    public function __construct(
        private WorkerClient $worker,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Analyze Phel source',
            'description' => 'Run semantic analysis without evaluating definitions and return the diagnostics (unresolved symbols, '
                . 'arity errors, ...): code, severity, message, uri, 1-based startLine/startCol/endLine/endCol, errorCode, '
                . "suggestions and fix. Pass source and uri for unsaved text, or path for a file on disk. The file's "
                . 'dependencies are loaded, so their top-level code runs, in a child process with a deadline.',
            'inputSchema' => ToolSchema::object([
                'source' => ToolSchema::string('Phel source text to analyze. Requires uri.'),
                'uri' => ToolSchema::string('Path or URI the source belongs to; diagnostics report it, and it locates the namespace.'),
                'path' => ToolSchema::string('A .phel file to analyze instead of source, relative to the project directory.'),
            ]),
            'annotations' => ToolSchema::annotations('Analyze Phel source', false),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        [$source, $uri] = $this->input($arguments);

        $timeout = McpConfig::ANALYZE_TIMEOUT_SECONDS;
        [$outcome, $payload] = $this->worker->run(WorkerTasks::ANALYZE, ['source' => $source, 'uri' => $uri], $timeout, $cancellation);

        return ProcessFailure::unfinished($outcome, 'Analysis', $timeout)
            ?? WorkerResult::of($payload)
            ?? ProcessFailure::noResult($outcome, 'The analysis process');
    }

    /**
     * @return array{string, string}
     */
    private function input(ToolArguments $arguments): array
    {
        $path = $arguments->optionalString('path');
        if ($path !== null) {
            if ($arguments->has('source') || $arguments->has('uri')) {
                throw new InvalidToolArgumentException('Pass either "path" or "source" with "uri", not both.');
            }

            $file = realpath($path);
            $source = $file !== false && is_file($file) ? @file_get_contents($file) : false;
            if ($file === false || $source === false) {
                throw new InvalidToolArgumentException(sprintf('Cannot read "%s".', $path));
            }

            return [$source, $file];
        }

        if (!$arguments->has('source')) {
            throw new InvalidToolArgumentException('Pass "source" with "uri", or "path".');
        }

        return [$arguments->requiredString('source'), $arguments->requiredString('uri')];
    }
}

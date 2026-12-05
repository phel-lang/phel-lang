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

use function trim;

/**
 * The `phel doc --format=json` search. It loads namespaces to read their
 * docs, which runs their top-level code, so it runs in a `_mcp-worker`
 * child with a deadline (ADR 0024).
 *
 * @internal
 */
final readonly class DocTool implements ToolInterface
{
    public const string NAME = 'doc';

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
            'title' => 'Search Phel documentation',
            'description' => 'Search the documentation of Phel functions and macros by name, as `phel doc --format=json` does: '
                . 'a similarity match on namespace/name, best first. Each match has namespace, name, the require form to use, '
                . 'signatures, doc, example and docUrl. No match is an empty list, not an error. Without namespaces it '
                . "searches the standard library and the project's namespaces, loading them in a child process first; "
                . 'projectLoadError says why a project namespace could not load.',
            'inputSchema' => ToolSchema::object([
                'search' => ToolSchema::string('Function name or part of it, e.g. "reduce" or "string/join".'),
                'namespaces' => ToolSchema::stringList('Namespaces to search, e.g. ["phel.string"]. Default: the standard library and the project.'),
            ], ['search']),
            'annotations' => ToolSchema::annotations('Search Phel documentation', false),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $search = trim($arguments->requiredString('search'));
        if ($search === '') {
            throw new InvalidToolArgumentException('Argument "search" is empty; name the function to look up.');
        }

        $timeout = McpConfig::DOC_TIMEOUT_SECONDS;
        [$outcome, $payload] = $this->worker->run(
            WorkerTasks::DOC,
            ['search' => $search, 'namespaces' => $arguments->optionalStringList('namespaces')],
            $timeout,
            $cancellation,
        );

        return ProcessFailure::unfinished($outcome, 'The documentation search', $timeout)
            ?? WorkerResult::of($payload)
            ?? ProcessFailure::noResult($outcome, 'The documentation search');
    }
}

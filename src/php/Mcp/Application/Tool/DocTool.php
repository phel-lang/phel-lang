<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Shared\Facade\ApiFacadeInterface;

use function trim;

/**
 * The `phel doc --format=json` search, in process.
 *
 * @internal
 */
final readonly class DocTool implements ToolInterface
{
    public const string NAME = 'doc';

    public function __construct(
        private ApiFacadeInterface $apiFacade,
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
                . 'signatures, doc, example and docUrl. No match is an empty list, not an error.',
            'inputSchema' => ToolSchema::object([
                'search' => ToolSchema::string('Function name or part of it, e.g. "reduce" or "string/join".'),
                'namespaces' => ToolSchema::stringList('Namespaces to search, e.g. ["phel.string"]. Default: all loaded ones.'),
            ], ['search']),
            'annotations' => ToolSchema::annotations('Search Phel documentation', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $search = trim($arguments->requiredString('search'));
        if ($search === '') {
            throw new InvalidToolArgumentException('Argument "search" is empty; name the function to look up.');
        }

        return ToolResult::success([
            'matches' => $this->apiFacade->searchFunctionDocs($search, $arguments->optionalStringList('namespaces')),
        ]);
    }
}

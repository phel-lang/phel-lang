<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\ListLimit;
use Phel\Mcp\Application\ProjectIndexCache;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Facade\ApiFacadeInterface;

use function array_map;

/**
 * Find references over the project index.
 *
 * @internal
 */
final readonly class ReferencesTool implements ToolInterface
{
    public const string NAME = 'references';

    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private ProjectIndexCache $index,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Find references to a Phel symbol',
            'description' => 'List the places in the project (configured source and test directories) that use a symbol: '
                . 'bare in its own namespace, fully qualified, through an :as alias or a :refer. Each reference has uri and '
                . 'the 1-based span of the name (line, col, endLine, endCol; endCol is one past the last character). '
                . 'Uses are read from the source text, so a use that only a macro expansion produces is not listed.',
            'inputSchema' => ToolSchema::symbolQuery(),
            'annotations' => ToolSchema::annotations('Find references to a Phel symbol', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $index = $this->index->get();
        $namespace = $arguments->requiredString('namespace');
        $symbol = $arguments->requiredString('symbol');

        // Resolve first, as `resolve` does, so a name the namespace refers or
        // aliases finds the uses of its definition in the defining namespace.
        $definition = $this->apiFacade->resolveSymbol($index, $namespace, $symbol);
        $locations = $definition instanceof Definition
            ? $this->apiFacade->findReferences($index, $definition->namespace, $definition->name)
            : $this->apiFacade->findReferences($index, $namespace, $symbol);

        return ToolResult::success(ListLimit::payload(
            'references',
            array_map(static fn(Location $location): array => $location->toArray(), $locations),
            ListLimit::REFERENCES,
        ));
    }
}

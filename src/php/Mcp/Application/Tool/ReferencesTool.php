<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\ProjectIndexCache;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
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
            'description' => 'List the places in the project (configured source and test directories) that use a symbol. Each '
                . 'reference has uri and 1-based line, col, endLine and endCol. An empty list means no use was found.',
            'inputSchema' => ToolSchema::symbolQuery(),
            'annotations' => ToolSchema::annotations('Find references to a Phel symbol', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $locations = $this->apiFacade->findReferences(
            $this->index->get(),
            $arguments->requiredString('namespace'),
            $arguments->requiredString('symbol'),
        );

        return ToolResult::success([
            'references' => array_map(static fn(Location $location): array => $location->toArray(), $locations),
        ]);
    }
}

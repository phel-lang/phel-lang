<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Application\ProjectIndexCache;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Shared\Facade\ApiFacadeInterface;

/**
 * Jump to definition over the project index.
 *
 * @internal
 */
final readonly class ResolveTool implements ToolInterface
{
    public const string NAME = 'resolve';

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
            'title' => 'Find a Phel definition',
            'description' => 'Find where a symbol is defined in the project (configured source and test directories). Returns '
                . 'definition with namespace, name, uri, 1-based line and col, kind, signature, docstring and flags, or '
                . 'definition null when the symbol is not defined there.',
            'inputSchema' => ToolSchema::symbolQuery(),
            'annotations' => ToolSchema::annotations('Find a Phel definition', true),
        ];
    }

    public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
    {
        $definition = $this->apiFacade->resolveSymbol(
            $this->index->get(),
            $arguments->requiredString('namespace'),
            $arguments->requiredString('symbol'),
        );

        return ToolResult::success(['definition' => $definition?->toArray()]);
    }
}

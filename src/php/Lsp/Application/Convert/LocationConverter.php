<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Convert;

use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;

use function mb_strlen;

/**
 * Convert Api Location/Definition value objects into LSP Location shapes.
 *
 * @phpstan-import-type LspLocation from PositionConverter
 *
 * @internal
 */
final readonly class LocationConverter
{
    public function __construct(
        private PositionConverter $positions,
        private UriConverter $uris,
    ) {}

    /**
     * @return LspLocation
     */
    public function fromLocation(Location $location): array
    {
        return [
            'uri' => $this->uris->toClientUri($location->uri),
            'range' => $this->positions->toLspRange(
                $location->line,
                $location->col,
                $location->endLine > 0 ? $location->endLine : $location->line,
                $location->endCol > 0 ? $location->endCol : $location->col + 1,
                $location->uri,
            ),
        ];
    }

    /**
     * @return LspLocation
     */
    public function fromDefinition(Definition $definition): array
    {
        $endCol = $definition->col + max(1, mb_strlen($definition->writtenName()));

        return [
            'uri' => $this->uris->toClientUri($definition->uri),
            'range' => $this->positions->toLspRange(
                $definition->line,
                $definition->col,
                $definition->line,
                $endCol,
                $definition->uri,
            ),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Phel\Mcp\Application;

use Phel\Mcp\Domain\Tool\ToolInterface;

use function array_keys;
use function array_map;
use function array_values;
use function is_array;

/**
 * The tools in the fixed order `tools/list` returns them. A stable order
 * lets clients cache the list and keeps model prompt caches warm.
 *
 * @internal
 */
final readonly class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools;

    /**
     * @param list<ToolInterface> $tools
     */
    public function __construct(array $tools)
    {
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name()] = $tool;
        }

        $this->tools = $byName;
    }

    public function find(string $name): ?ToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->tools);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        return array_values(array_map(static fn(ToolInterface $tool): array => $tool->definition(), $this->tools));
    }

    /**
     * The argument names a tool's input schema declares.
     *
     * @return list<string>
     */
    public static function argumentNames(ToolInterface $tool): array
    {
        $properties = $tool->definition()['inputSchema']['properties'] ?? [];

        return is_array($properties) ? array_keys($properties) : [];
    }
}

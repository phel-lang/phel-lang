<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * @internal
 */
final readonly class AgentPlatform
{
    /**
     * @param list<string>         $signals project-root paths whose presence marks this platform as in use
     * @param McpConfigTarget|null $mcp     the project file `--mcp` registers the server in; null when the platform has none
     */
    public function __construct(
        public string $key,
        public string $source,
        public string $target,
        public array $signals = [],
        public ?McpConfigTarget $mcp = null,
    ) {}
}

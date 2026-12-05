<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * The project file a platform reads MCP servers from, and how to edit it.
 *
 * @internal
 */
final readonly class McpConfigTarget
{
    /**
     * @param string $path relative to the project root
     * @param string $note what the user needs to know after it is written
     */
    public function __construct(
        public string $path,
        public McpConfigEditorInterface $editor,
        public string $note = '',
    ) {}
}

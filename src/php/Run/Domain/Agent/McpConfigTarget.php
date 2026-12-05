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
     * @param string      $path         relative to the project root
     * @param string      $note         what the user needs to know after it is written
     * @param string|null $rootVariable the variable the tool expands to the project
     *                                  root in an entry, for a tool whose relative
     *                                  paths do not resolve from it
     */
    public function __construct(
        public string $path,
        public McpConfigEditorInterface $editor,
        public string $note = '',
        public ?string $rootVariable = null,
    ) {}
}

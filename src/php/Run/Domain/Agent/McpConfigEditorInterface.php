<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * Edits the `phel` server entry in the text of one tool config file and
 * leaves every other byte as the user wrote it. Pure: text in, text out.
 *
 * Every method throws UnsupportedMcpConfigException when the text holds
 * something it cannot edit safely.
 *
 * @internal
 */
interface McpConfigEditorInterface
{
    /**
     * The `phel` entry in $contents, or null when there is none. An entry
     * that has no command reads as an entry with an empty command.
     */
    public function read(string $contents): ?McpServerEntry;

    /**
     * $contents with the `phel` entry set to $entry. Returns $contents
     * unchanged when the entry already has that command and those arguments.
     * Empty $contents yields a new file.
     */
    public function withEntry(string $contents, McpServerEntry $entry): string;

    /**
     * $contents without the `phel` entry. $dropEmptyContainer also removes the
     * server map when the entry was its last member, because the install
     * added that map.
     */
    public function withoutEntry(string $contents, bool $dropEmptyContainer): string;

    /**
     * Whether the server map exists, so an install can record that it added it.
     */
    public function hasContainer(string $contents): bool;

    /**
     * Whether nothing but an empty document is left, so an uninstall may
     * delete a file the install created.
     */
    public function isEmpty(string $contents): bool;
}

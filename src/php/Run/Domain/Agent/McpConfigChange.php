<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * What `agent-install --mcp` did, or would do under `--dry-run`, to one tool
 * config file.
 *
 * @internal
 */
enum McpConfigChange
{
    /**
     * The file did not exist; it now holds only the `phel` entry.
     */
    case Created;
    /**
     * The file existed without a `phel` entry; the entry was added.
     */
    case Added;
    /**
     * The `phel` entry had another command or arguments; it was rewritten.
     */
    case Updated;
    /**
     * The `phel` entry was already current; nothing was written.
     */
    case Unchanged;

    /**
     * The plain entry an agnostic-ai pack recorded; left for agnostic-ai to manage.
     */
    case PackEntry;
    /**
     * The `phel` entry was removed and the rest of the file kept.
     */
    case Removed;
    /**
     * The install had created the file and nothing else was in it, so it was deleted.
     */
    case Deleted;
    /**
     * The `phel` entry was there before the install, so a plain uninstall left it.
     */
    case Kept;
    /**
     * A link puts the file outside the project, so a plain uninstall did not look into it.
     */
    case Outside;
    /**
     * There was no `phel` entry to remove.
     */
    case Absent;
}

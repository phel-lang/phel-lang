<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

/**
 * `agent-install --check` on a `phel` entry the manifest says was installed.
 *
 * @internal
 */
enum McpConfigStatus
{
    case Current;
    /**
     * The file or the entry is gone.
     */
    case Missing;
    /**
     * The entry starts the server another way than an install would write now, or the file no longer parses.
     */
    case Outdated;
}

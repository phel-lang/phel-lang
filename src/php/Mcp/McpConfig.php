<?php

declare(strict_types=1);

namespace Phel\Mcp;

use Gacela\Framework\AbstractConfig;

/**
 * Deadlines of the child process tools, in seconds.
 *
 * @internal
 */
final class McpConfig extends AbstractConfig
{
    public const int EVAL_DEFAULT_TIMEOUT_SECONDS = 30;

    public const int EVAL_MAX_TIMEOUT_SECONDS = 300;

    public const int TEST_DEFAULT_TIMEOUT_SECONDS = 300;

    public const int TEST_MAX_TIMEOUT_SECONDS = 1800;

    public const int LINT_TIMEOUT_SECONDS = 300;

    public const int EXPLAIN_TIMEOUT_SECONDS = 60;
}

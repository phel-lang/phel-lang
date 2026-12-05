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

    public const int ANALYZE_TIMEOUT_SECONDS = 60;

    public const int DOC_TIMEOUT_SECONDS = 120;

    /** How long requests received before stdin closed may still run (ADR 0024). */
    public const int INPUT_CLOSED_GRACE_SECONDS = 10;

    /** How far past its deadline a child's own time limit fires (ADR 0024). */
    public const int CHILD_TIME_LIMIT_GRACE_SECONDS = 5;
}

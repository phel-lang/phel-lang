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

    /**
     * The `_mcp-worker` child's memory_limit (ADR 0024). A cold `eval`
     * peaked at 173 MB, a cold `doc` loading 400 project namespaces at 216 MB.
     */
    public const string WORKER_MEMORY_LIMIT = '1G';

    /**
     * How long requests received before stdin closed may still run, all
     * together (ADR 0024). A cold first call took 8 s (eval) to 11 s (doc)
     * on a laptop and a warm one under 1 s, so a piped `printf` works.
     */
    public const int INPUT_CLOSED_GRACE_SECONDS = 15;

    /** Temp files of a killed server older than this are removed at the next start: past the longest deadline. */
    public const int STALE_TEMP_FILE_SECONDS = self::TEST_MAX_TIMEOUT_SECONDS + 60;

    /** How far past its deadline a child's own time limit fires (ADR 0024). */
    public const int CHILD_TIME_LIMIT_GRACE_SECONDS = 5;
}

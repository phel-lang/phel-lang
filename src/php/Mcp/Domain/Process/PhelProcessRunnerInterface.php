<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Process;

use Phel\Mcp\Domain\Tool\CancellationToken;

/**
 * Runs the current `phel` binary as a child process in the working
 * directory, with stdin closed, and stops it at the deadline or when the
 * request is cancelled.
 *
 * @internal
 */
interface PhelProcessRunnerInterface
{
    /**
     * @param list<string> $arguments the `phel` arguments, command name first
     */
    public function run(array $arguments, int $timeoutSeconds, CancellationToken $cancellation): ProcessOutcome;
}

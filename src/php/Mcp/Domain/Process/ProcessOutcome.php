<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Process;

/**
 * How a `phel` child process ended. A child stopped at its deadline or on a
 * cancellation has no meaningful exit code.
 *
 * @internal
 */
final readonly class ProcessOutcome
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $timedOut = false,
        public bool $cancelled = false,
    ) {}

    public function finished(): bool
    {
        return !$this->timedOut && !$this->cancelled;
    }
}

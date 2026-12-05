<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Transport;

use function hrtime;

/**
 * Why the server is stopping, and so when running work must stop with it.
 *
 * - A termination signal stops work at once; the server then exits.
 * - Closed stdin is the client's request to shut down (MCP stdio
 *   lifecycle). Requests already received are still served, so piping
 *   requests with `printf` works, but all of them within one short grace
 *   from when stdin closed: past it a running child is stopped, a queued
 *   request is answered at once that it was stopped, and the server exits.
 *
 * @internal
 */
final class ServerShutdown
{
    private ?int $signal = null;

    private ?int $inputClosedAt = null;

    public function __construct(
        private readonly int $inputClosedGraceSeconds,
    ) {}

    public function signal(int $signal): void
    {
        $this->signal = $signal;
    }

    public function signalled(): ?int
    {
        return $this->signal;
    }

    public function noteInputClosed(): void
    {
        $this->inputClosedAt ??= (int) hrtime(true);
    }

    public function stopsWork(): bool
    {
        if ($this->signal !== null) {
            return true;
        }

        return $this->inputClosedAt !== null
            && (int) hrtime(true) - $this->inputClosedAt >= $this->inputClosedGraceSeconds * 1_000_000_000;
    }
}

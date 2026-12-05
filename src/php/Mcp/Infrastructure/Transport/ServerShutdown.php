<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Transport;

use function hrtime;
use function max;

/**
 * Why the server is stopping, and so when running work must stop with it.
 *
 * - A termination signal stops work at once; the server then exits.
 * - Closed stdin is the client's request to shut down (MCP stdio
 *   lifecycle). Requests already received are still served, so piping
 *   requests with `printf` works, but each only for a short grace from
 *   when stdin closed or the request started, whichever is later: past it
 *   a child that is still running is stopped. The server exits once the
 *   received requests are answered.
 *
 * @internal
 */
final class ServerShutdown
{
    private ?int $signal = null;

    private ?int $inputClosedAt = null;

    private int $requestStartedAt = 0;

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

    public function beginRequest(): void
    {
        $this->requestStartedAt = (int) hrtime(true);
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
            && (int) hrtime(true) - max($this->inputClosedAt, $this->requestStartedAt) >= $this->inputClosedGraceSeconds * 1_000_000_000;
    }
}

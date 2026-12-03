<?php

declare(strict_types=1);

namespace Phel\Fiber\Domain;

/**
 * Common contract for values that can be blocked on via the scheduler.
 *
 * Both Promise and Future implement this so {@see Scheduler::await} can
 * park the caller until the value is ready.
 *
 * @internal
 */
interface Awaitable
{
    /**
     * Whether this awaitable is in a final state (delivered, failed,
     * or cancelled). A realized awaitable never transitions back.
     */
    public function isRealized(): bool;

    /**
     * Blocks until realized and returns the stored value.
     *
     * A {@see Promise} returns its delivered value verbatim, even when that
     * value is itself a Throwable. A {@see Future} additionally rethrows the
     * exception its body threw (captured during execution), rather than
     * returning it as a value.
     *
     * Waits through {@see Scheduler::waitUntil()}, which also runs the
     * AMPHP event loop when called outside a scheduler fiber.
     */
    public function deref(): mixed;

    /**
     * Blocks up to $timeoutMs milliseconds and returns the stored value.
     * Returns $timeoutVal on timeout. 0 returns $timeoutVal immediately.
     */
    public function derefWithTimeout(int $timeoutMs, mixed $timeoutVal): mixed;
}

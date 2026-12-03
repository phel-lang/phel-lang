<?php

declare(strict_types=1);

namespace Phel\Fiber\Domain;

use Fiber;
use Throwable;

use function Amp\delay;
use function count;
use function max;
use function microtime;
use function min;

/**
 * Cooperative single-threaded scheduler for Phel fibers.
 *
 * Runs a FIFO ready-queue of suspended fibers, resuming them one at a time.
 * When a fiber yields (`Fiber::suspend()`) it is re-enqueued at the tail so
 * sibling fibers can run. Long CPU-bound work inside a fiber blocks the
 * scheduler until the fiber cooperatively yields.
 *
 * Usable as a process-wide singleton via {@see instance()} or injected as an
 * instance for tests.
 *
 * @internal
 */
final class Scheduler
{
    private static ?self $instance = null;

    /** @var list<Fiber> */
    private array $ready = [];

    private int $sleepUsec = 500;

    /** Shared by every instance: a fiber any scheduler runs must yield, never block. */
    private static ?Fiber $running = null;

    /** Fibers that went back to waiting, so a pass can tell polling from progress. */
    private int $waitingSuspends = 0;

    private float $lastEventLoopTurn = 0.0;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Replace or clear the process-wide singleton. Tests use this to swap
     * in an isolated instance; production code never touches it.
     */
    public static function setInstance(?self $scheduler): void
    {
        self::$instance = $scheduler;
    }

    /**
     * How long the top-level busy-poll sleeps between checks when waiting
     * on an unrealized awaitable outside a Fiber. Defaults to 500 microseconds.
     */
    public function setSleepMicroseconds(int $sleepUsec): void
    {
        $this->sleepUsec = max(0, $sleepUsec);
    }

    public function sleepMicroseconds(): int
    {
        return $this->sleepUsec;
    }

    /**
     * Enqueue a suspended fiber for later resumption. Terminated fibers are
     * silently dropped so callers do not need to pre-filter.
     */
    public function enqueue(Fiber $fiber): void
    {
        if ($fiber->isTerminated()) {
            return;
        }

        $this->ready[] = $fiber;
    }

    public function readyCount(): int
    {
        return count($this->ready);
    }

    public function hasReady(): bool
    {
        return $this->ready !== [];
    }

    /**
     * Resume exactly one ready fiber. Returns true if a fiber was advanced,
     * false when the queue was empty.
     */
    public function tick(): bool
    {
        if ($this->ready === []) {
            return false;
        }

        $fiber = array_shift($this->ready);
        $this->advance($fiber);
        return true;
    }

    /**
     * Drain the ready queue until empty. Intended for top-level loops that
     * need every scheduled fiber to make progress. Fibers that re-suspend
     * during a tick are re-enqueued by the awaitable they block on, so this
     * loop terminates only when nothing is left to run.
     *
     * WARNING: a fiber that loops without ever calling Fiber::suspend() never
     * leaves the ready queue, so this blocks indefinitely. Use it for test
     * harnesses and top-level event loops, not for unbounded production async
     * work.
     */
    public function runUntilIdle(): void
    {
        while ($this->tick()) {
            // keep going until the queue empties
        }
    }

    /**
     * Block until $awaitable is realized, then return its stored value.
     */
    public function await(Awaitable $awaitable): mixed
    {
        $this->waitUntil($awaitable->isRealized(...));

        return $awaitable->deref();
    }

    /**
     * Wait until $isDone returns true or $deadline (a `microtime(true)`
     * value) passes. Returns false on timeout.
     *
     * A fiber a scheduler runs yields with `Fiber::suspend()`. Anywhere
     * else (the top level, or a fiber the AMPHP event loop runs) the ready
     * queue is drained and the event loop gets a turn, so a `future` body
     * running on AMPHP can deliver what this caller waits for.
     *
     * @param callable(): bool $isDone
     */
    public function waitUntil(callable $isDone, ?float $deadline = null): bool
    {
        if ($this->isRunningSchedulerFiber()) {
            while (!$isDone()) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }

                ++$this->waitingSuspends;
                Fiber::suspend();
            }

            return true;
        }

        while (!$isDone()) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                return false;
            }

            $progressed = $this->runReadyPass();
            if ($this->checkAfterPass($isDone)) {
                return true;
            }

            $this->yieldToEventLoop($progressed, $deadline);
        }

        return true;
    }

    /**
     * Resume each fiber that is ready now once. Returns false when every
     * resumed fiber only went back to waiting.
     */
    private function runReadyPass(): bool
    {
        $waitingBefore = $this->waitingSuspends;
        $resumed = 0;
        for ($pending = count($this->ready); $pending > 0 && $this->tick(); --$pending) {
            ++$resumed;
        }

        return $this->waitingSuspends - $waitingBefore < $resumed;
    }

    /**
     * Lets the AMPHP event loop run timers and fibers. While fibers of this
     * scheduler make progress, the loop gets a turn at most once per sleep
     * interval, so a long chain of them is not slowed by a turn per pass.
     * When none can (all are waiting, or none is ready) it sleeps in the
     * loop, never past the deadline.
     */
    private function yieldToEventLoop(bool $progressed, ?float $deadline): void
    {
        $interval = $this->sleepUsec / 1_000_000;
        $now = microtime(true);
        if ($progressed) {
            if ($now - $this->lastEventLoopTurn < $interval) {
                return;
            }

            $seconds = 0.0;
        } else {
            $seconds = $deadline === null ? $interval : max(0.0, min($interval, $deadline - $now));
        }

        delay($seconds);
        $this->lastEventLoopTurn = microtime(true);
    }

    /**
     * The pass may have run the fiber that delivers, which PHPStan cannot see.
     *
     * @param callable(): bool $isDone
     *
     * @phpstan-impure
     */
    private function checkAfterPass(callable $isDone): bool
    {
        return $isDone();
    }

    private function isRunningSchedulerFiber(): bool
    {
        $current = Fiber::getCurrent();

        return $current instanceof Fiber && $current === self::$running;
    }

    private function advance(Fiber $fiber): void
    {
        if ($fiber->isTerminated()) {
            return;
        }

        $previous = self::$running;
        self::$running = $fiber;
        try {
            if (!$fiber->isStarted()) {
                $fiber->start();
            } elseif ($fiber->isSuspended()) {
                $fiber->resume();
            }
        } catch (Throwable) {
            // Fiber body raised; its owning Future (if any) has already
            // captured the throwable. Drop the fiber here so the scheduler
            // does not re-enqueue it.
            return;
        } finally {
            self::$running = $previous;
        }

        if ($this->stillRunnable($fiber)) {
            $this->ready[] = $fiber;
        }
    }

    /**
     * Opaque check so static analysers do not treat the post-run fiber state
     * as a compile-time constant: `start()`/`resume()` transition the fiber
     * internally and PHPStan cannot see the mutation through the extension.
     *
     * @phpstan-impure
     */
    private function stillRunnable(Fiber $fiber): bool
    {
        return !$fiber->isTerminated() && $fiber->isSuspended();
    }
}

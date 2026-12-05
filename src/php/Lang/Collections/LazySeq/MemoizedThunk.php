<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Fiber;
use Throwable;

use function array_pop;
use function assert;
use function is_object;
use function spl_object_id;

/**
 * A wrapper around a thunk (nullary function) that memoizes its result.
 * This ensures the thunk is only invoked once, and subsequent calls return
 * the cached result. This is critical for maintaining persistence in lazy
 * sequences - multiple calls to cdr() on the same instance must return
 * consistent results even when the thunk closes over mutable state like generators.
 */
final class MemoizedThunk
{
    /** @var (callable(): mixed)|null The thunk to invoke (null after first invocation) */
    private $fn;

    /** @var bool Whether the thunk has been invoked */
    private bool $realized = false;

    /** @var mixed The memoized result of invoking the thunk */
    private mixed $result = null;

    /**
     * What the thunk threw. Rethrown on every later call: a generator behind
     * the thunk is closed by the throw, so running it again would read as an
     * empty rest instead of the error.
     */
    private ?Throwable $error = null;

    /**
     * Results handed over by destructors that ran while a release was already
     * draining. See {@see self::__destruct()}.
     *
     * @var list<object>
     */
    private static array $graveyard = [];

    /** Who drains {@see self::$graveyard}, as in {@see LazySeq::$burying}. */
    private static int|bool $burying = false;

    /**
     * @param callable(): mixed $fn The thunk to memoize
     */
    public function __construct(callable $fn)
    {
        $this->fn = $fn;
    }

    /**
     * Releases the memoized rest without recursing into it, as
     * {@see LazySeq::__destruct()} does: a `ChunkedSeq` holds the thunk for its
     * next chunk, whose result is the next `ChunkedSeq`, so freeing a long
     * chunked seq recursed once per chunk.
     */
    public function __destruct()
    {
        $child = $this->result ?? $this->fn;
        if (!is_object($child)) {
            return;
        }

        $owner = self::$burying;
        if ($owner === true || ($owner !== false && ($fiber = Fiber::getCurrent()) instanceof Fiber && $owner === spl_object_id($fiber))) {
            self::$graveyard[] = $child;

            return;
        }

        $fiber = Fiber::getCurrent();
        self::$burying = $fiber instanceof Fiber ? spl_object_id($fiber) : true;
        // This frame can be suspended mid-drain; holding the fiber here would
        // keep a dropped fiber alive until the cycle collector runs.
        unset($fiber);
        // Detach first: once this returns, the engine would free these
        // properties itself and recurse into them.
        $this->result = null;
        $this->fn = null;
        $error = null;
        try {
            // Dropping `$child` frees it, and its own link lands in the queue.
            // A throwing destructor restarts the inner loop, which goes on
            // with the queue as it stands.
            while (true) {
                try {
                    while (true) {
                        $child = null;
                        if (self::$graveyard === []) {
                            break 2;
                        }

                        $child = array_pop(self::$graveyard);
                    }
                } catch (Throwable $throwable) {
                    $error ??= $throwable;
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in
            // either order, and a stale owner would queue links nobody drains.
            // A drain resumed after this nests one level per link, still flat.
            self::$burying = false;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * Invokes the thunk if not already invoked, and returns the memoized result.
     *
     * @return mixed The result of invoking the thunk
     */
    public function invoke(): mixed
    {
        if (!$this->realized) {
            if ($this->error instanceof Throwable) {
                throw $this->error;
            }

            $fn = $this->fn;
            assert($fn !== null, 'Thunk must not be null before realization');
            try {
                $this->result = $fn();
            } catch (Throwable $throwable) {
                $this->error = $throwable;

                throw $throwable;
            }

            $this->realized = true;
            $this->fn = null; // Allow garbage collection
        }

        return $this->result;
    }
}

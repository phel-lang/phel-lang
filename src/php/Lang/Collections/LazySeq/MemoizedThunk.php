<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Fiber;
use Phel\Lang\Collections\ReleaseErrors;
use RuntimeException;
use Throwable;

use function assert;
use function gc_status;
use function is_object;
use function spl_object_id;
use function sprintf;

/**
 * A wrapper around a thunk (nullary function) that memoizes its result.
 * This ensures the thunk is only invoked once, and subsequent calls return
 * the cached result. This is critical for maintaining persistence in lazy
 * sequences - multiple calls to cdr() on the same instance must return
 * consistent results even when the thunk closes over mutable state like generators.
 */
final class MemoizedThunk
{
    use ReleaseQueueTrait;

    /** @var (callable(): mixed)|null The thunk to invoke (null after first invocation) */
    private $fn;

    /** @var bool Whether the thunk has been invoked */
    private bool $realized = false;

    /** @var mixed The memoized result of invoking the thunk */
    private mixed $result = null;

    /**
     * What the thunk threw, as text: every later call throws a
     * `RuntimeException` naming it, as a generator behind the thunk is closed
     * by the throw and running it again would read as an empty rest. Not the
     * error itself: its trace often holds the seq, a cycle that keeps the
     * whole seq alive until the cycle collector runs.
     */
    private ?string $failure = null;

    /**
     * @param callable(): mixed $fn The thunk to memoize
     */
    public function __construct(callable $fn)
    {
        $this->fn = $fn;
        if (!self::$settled) {
            $this->settle();
        }
    }

    /**
     * Releases the memoized rest without recursing into it, as
     * {@see LazySeq::__destruct()} does: a `ChunkedSeq` holds the thunk for its
     * next chunk, whose result is the next `ChunkedSeq`, so freeing a long
     * chunked seq recursed once per chunk.
     *
     * @internal called by the engine; not part of the public API
     */
    public function __destruct()
    {
        // Most calls return here and let the engine free the link itself. A
        // pseudo-random one in 32 cuts the recursion. Not every 32nd: a fixed
        // period can lock onto a regular shape, such as a seq whose elements
        // are seqs, and never cut the spine. This full-period generator never
        // goes more than 364 calls of one class without a cut, from any state.
        // A cut that lands on an element does not cut the spine, so the
        // spine's longest uncut run grows with the calls per element: 403
        // links with one, at most 3,850 (at 768 calls per link) over a full
        // scan. A fiber with the default stack crashed at 15,000 links, about
        // 2.6 times that; a smaller `fiber.stack_size` leaves less. A nesting
        // depth count cannot see the engine's recursion: it frees the
        // properties after this returns.
        if (((self::$released = (self::$released * 1103515245 + 12345) & 0x7FFFFFFF) & self::$cutMask) !== 0) {
            return;
        }

        $child = $this->result ?? $this->fn;
        if (!is_object($child)) {
            return;
        }

        $owner = self::$burying;
        if ($owner === true || ($owner !== false && ($fiber = Fiber::getCurrent()) instanceof Fiber && $owner === spl_object_id($fiber))) {
            self::$graveyard[] = $child;

            return;
        }

        // Detaching empties this object, which is only safe when it is really
        // being freed. PHP also calls destructors on objects that survive: on
        // every live object once shutdown functions have run, and on cycle
        // members during collection, which a destructor can resurrect.
        if (self::$shuttingDown) {
            // Kept, not detached: holding the link stops the engine recursing
            // into it, and nothing is emptied. Until the destructor pass, the
            // next seq built drops it, so a seq streamed in a shutdown function
            // is still freed as it goes.
            self::$graveyard[] = $child;
            self::$settled = false;
            self::$releasedSinceMark = true;
            $error = self::$deferredError;
            if ($error instanceof Throwable) {
                self::$deferredError = null;

                throw $error;
            }

            return;
        }

        // Keeping the link would resurrect garbage until a later drain and a
        // second collection, and the collector frees it recursively anyway.
        if (gc_status()['running']) {
            return;
        }

        self::$graveyard[] = $child;
        unset($child);
        // Detach first: once this returns, the engine would free these
        // properties itself and recurse into them.
        $this->result = null;
        $this->fn = null;
        $error = $this->drain();
        if (self::$deferredError instanceof Throwable) {
            $error = $error instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : self::$deferredError;
            self::$deferredError = null;
        }

        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * @internal printers read it to show a seq without running its thunk
     */
    public function isRealized(): bool
    {
        return $this->realized;
    }

    /**
     * Invokes the thunk if not already invoked, and returns the memoized result.
     *
     * @return mixed The result of invoking the thunk
     */
    public function invoke(): mixed
    {
        if (!$this->realized) {
            if ($this->failure !== null) {
                throw new RuntimeException($this->failure);
            }

            $fn = $this->fn;
            assert($fn !== null, 'Thunk must not be null before realization');
            try {
                $this->result = $fn();
            } catch (Throwable $throwable) {
                $this->failure = sprintf('A generator-backed seq failed on an earlier read with %s: %s', $throwable::class, $throwable->getMessage());

                throw $throwable;
            }

            $this->realized = true;
            $this->fn = null; // Allow garbage collection
        }

        return $this->result;
    }
}

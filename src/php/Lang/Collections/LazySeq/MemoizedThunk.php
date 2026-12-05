<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LazySeq;

use Fiber;
use Phel\Lang\Collections\ReleaseErrors;
use RuntimeException;
use Throwable;

use function array_pop;
use function assert;
use function gc_status;
use function is_object;
use function register_shutdown_function;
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
     * Results handed over by destructors that ran while a release was already
     * draining. See {@see self::__destruct()}.
     *
     * @var list<object>
     */
    private static array $graveyard = [];

    /** Who drains {@see self::$graveyard}, as in {@see LazySeq::$burying}. */
    private static int|bool $burying = false;

    /** State of the pseudo-random draw that picks which calls cut. */
    private static int $released = 0;

    /**
     * Bits of the draw that must all be zero for a call to cut: five bits, so
     * one call in 32. Zero once shutting down, so every call cuts.
     */
    private static int $cutMask = 0x1F0000;

    /** Whether the shutdown hook is registered. */
    private static bool $hooked = false;

    /**
     * False until the shutdown hook is registered, and again when links wait
     * in the queue outside a drain: kept during shutdown, or left by a fiber
     * dropped mid-drain. The constructor checks only this.
     */
    private static bool $settled = false;

    /**
     * Set by a shutdown function, so before PHP's destructor pass over live
     * objects, which must not empty them.
     */
    private static bool $shuttingDown = false;

    /** Set once the last shutdown function ran: the destructor pass is next. */
    private static bool $destructorPass = false;

    /** Whether a link was kept since {@see self::markDestructorPass()} last ran. */
    private static bool $releasedSinceMark = false;

    /** An error from a drain that a constructor ran, for the next release to throw. */
    private static ?Throwable $deferredError = null;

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

    /**
     * Frees the queued links one at a time. Dropping a link frees it, and the
     * cuts further down queue their own links. A throwing destructor restarts
     * the inner loop, which goes on with the queue as it stands.
     */
    private function drain(): ?Throwable
    {
        $fiber = Fiber::getCurrent();
        self::$burying = $fiber instanceof Fiber ? spl_object_id($fiber) : true;
        // This frame can be suspended mid-drain; holding the fiber here would
        // keep a dropped fiber alive until the cycle collector runs.
        unset($fiber);
        $error = null;
        try {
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
                    $error = $error instanceof Throwable ? ReleaseErrors::chain($error, $throwable) : $throwable;
                }
            }
        } finally {
            // Never back to an earlier owner: drains in two fibers can end in
            // either order, and a stale owner would queue links nobody drains.
            // A drain resumed after this nests one level per link, still flat.
            self::$burying = false;
            if (self::$graveyard !== []) {
                self::$settled = false;
            }
        }

        return $error;
    }

    /**
     * Marks the destructor pass, which comes after every shutdown function.
     * From then on a kept link may hang off an object whose destructor already
     * ran, which no longer stops the engine's recursion, so nothing drains the
     * queue. While seqs are still released, a shutdown function registered by
     * another may follow, so it registers itself again to stay last.
     */
    private static function markDestructorPass(): void
    {
        if (self::$releasedSinceMark) {
            self::$releasedSinceMark = false;
            register_shutdown_function(self::markDestructorPass(...));

            return;
        }

        self::$destructorPass = true;
    }

    private function settle(): void
    {
        if (!self::$hooked) {
            self::$hooked = true;
            // Registered on first use, so it runs before shutdown functions
            // registered later, whose releases then keep their links too. Not
            // from inside a shutdown function, to run after all of them: an
            // `exit()` in an earlier one would skip it, and the destructor
            // pass would empty seqs still in use.
            register_shutdown_function(static function (): void {
                self::$shuttingDown = true;
                self::$cutMask = 0;
                // Runs at least twice, so after the shutdown functions the
                // ones before it register.
                self::$releasedSinceMark = true;
                register_shutdown_function(self::markDestructorPass(...));
            });
        }

        if (self::$graveyard === []) {
            self::$settled = true;

            return;
        }

        // Links a dropped fiber left queued, or kept in a shutdown function:
        // building a seq is a cheap point to free them, so they do not wait
        // for the next long release. Not while another drain, a collection or
        // the destructor pass runs.
        if (self::$burying === false && !self::$destructorPass && !gc_status()['running']) {
            self::$settled = true;
            // Its errors wait for the next release, so they never cost this
            // build its seq.
            $error = $this->drain();
            if ($error instanceof Throwable) {
                self::$deferredError = self::$deferredError instanceof Throwable ? ReleaseErrors::chain(self::$deferredError, $error) : $error;
            }
        }
    }
}
